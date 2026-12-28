<?php

namespace App\Services;

use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\User;
use App\Services\InfoDot\CompanyCard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a blueprint into a real workbook: sheets, headings, formulas, formats, allowed values, colour rules,
 * charts and names. Templates are blueprints, and so is what comes back from an idea. A blueprint holds
 * structure and never figures, so nothing in a new workbook pretends to be someone's business.
 *
 * A text cell may name a company detail, such as {{ company_name }} (see CompanyCard::FIELDS). It is filled from the
 * company card the person saw and kept, and otherwise shows a readable placeholder such as [Company name]. A filled
 * cell is always text: a profile value that starts with "=" is written as it is, never run as a formula.
 */
class WorkbookBuilder
{
    public const MAX_SHEETS = 12;

    public const MAX_COLUMNS = 60;

    public const MAX_ROWS = 500;

    /** What a table's heading row looks like. */
    private const HEADING = ['bold' => true];

    public function __construct(private CellWriter $writer, private SheetCharts $charts, private SheetNames $names) {}

    /** A company detail named in a text cell. */
    public const PLACEHOLDER = '/\{\{\s*([a-z_]+)\s*\}\}/';

    /**
     * @param  array<string, mixed>  $blueprint
     * @param  array<string, string|null>|null  $card  the company card the person saw and chose to use; null fills nothing
     */
    public function build(array $blueprint, string $name, User $user, ?int $teamId, ?array $card = null): Spreadsheet
    {
        $fill = CompanyCard::fill($card);

        return DB::transaction(function () use ($blueprint, $name, $user, $teamId, $fill) {
            $spreadsheet = new Spreadsheet([
                'uuid' => (string) Str::uuid(),
                'owner_id' => $user->id,
                'team_id' => $teamId,
                'name' => $name,
                'settings' => [],
            ]);
            // Quietly: a new workbook starts with an empty sheet, and this one brings its own.
            $spreadsheet->saveQuietly();

            // Every sheet exists before any formula is written, because they read each other.
            $tabs = [];
            foreach ($blueprint['sheets'] as $order => $sheet) {
                $tabs[$order] = SheetTab::create(['spreadsheet_id' => $spreadsheet->id, 'name' => $sheet['name'], 'sort_order' => $order, 'color' => $sheet['color'] ?? null]);
            }
            foreach ($blueprint['sheets'] as $order => $sheet) {
                $this->fill($spreadsheet, $tabs[$order], $sheet, $user->id, $fill);
            }

            return $spreadsheet;
        }, StructureVersion::MOST_TRIES);
    }

    /**
     * @param  array<string, mixed>  $sheet
     * @param  array<string, string>  $fill  what each company detail becomes
     */
    private function fill(Spreadsheet $spreadsheet, SheetTab $tab, array $sheet, int $userId, array $fill): void
    {
        $edits = [];
        $widths = [];
        $allowed = [];
        foreach ($sheet['cells'] ?? [] as $reference => $cell) {
            $area = RangeText::parse($reference);
            $edits[] = self::filled(['row' => $area['r1'], 'col' => $area['c1'], 'value' => (string) (is_array($cell) ? $cell['v'] : $cell), 'x' => is_array($cell) ? ($cell['x'] ?? null) : null], $fill);
        }

        if (isset($sheet['table'])) {
            ['rows' => $rows, 'columns' => $columns] = $sheet['table'];
            $top = (int) ($sheet['table']['at'] ?? 0);
            foreach (array_values($columns) as $col => $column) {
                $edits[] = ['row' => $top, 'col' => $col, 'value' => $column['heading'], 'x' => self::HEADING];
                if (isset($column['width'])) {
                    $widths[$col] = $column['width'];
                }
                if (isset($column['allowed'])) {
                    $allowed[] = $this->allowedRule($top + 1, $top + $rows, $col, $column['allowed']);
                }
                if (! isset($column['formula']) && ! isset($column['format'])) {
                    continue;
                }
                for ($row = $top + 1; $row <= $top + $rows; $row++) {
                    $edits[] = ['row' => $row, 'col' => $col, 'value' => str_replace('{r}', (string) ($row + 1), $column['formula'] ?? ''), 'x' => $column['format'] ?? null];
                }
            }
        }

        // Allowed values on a block of cells outside a table: "F8:F22" => choices, one column at a time.
        foreach ($sheet['allowed'] ?? [] as $range => $choices) {
            $area = RangeText::parse($range);
            for ($col = $area['c1']; $col <= $area['c2']; $col++) {
                $allowed[] = $this->allowedRule($area['r1'], $area['r2'], $col, $choices);
            }
        }

        $this->writer->write($spreadsheet->id, $tab->id, array_map(fn (array $edit) => array_filter($edit, fn ($value) => $value !== null), $edits), $userId);

        foreach ($sheet['widths'] ?? [] as $letters => $width) {
            $widths[RangeText::parse($letters.'1')['c1']] = $width;
        }
        $rules = array_map(fn (array $rule) => [
            'id' => (string) Str::uuid(),
            'target' => 'column',
            'row' => (int) ($sheet['table']['at'] ?? 0) + 1,
            'col' => RangeText::parse($rule['column'].'1')['c1'],
            'operator' => $rule['operator'],
            'value' => $rule['value'],
            'color' => $rule['color'],
        ], $sheet['rules'] ?? []);

        SheetTab::updateLayout($tab->id, fn (array $layout) => array_filter([
            ...$layout,
            'col_widths' => $widths,
            'frozen_rows' => $sheet['frozen_rows'] ?? 0,
            'frozen_cols' => $sheet['frozen_cols'] ?? 0,
            'validation_rules' => $allowed,
            'conditional_formatting_rules' => $rules,
        ]));

        foreach ($sheet['charts'] ?? [] as $chart) {
            $this->charts->add($spreadsheet->id, $tab->id, $chart['title'], $chart['type'], $chart['data'], $chart['labels'] ?? null);
        }
        foreach ($sheet['names'] ?? [] as $name => $range) {
            $this->names->add($spreadsheet->id, $tab->id, $name, $range);
        }
    }

    /**
     * A text cell that names company details, with each one filled in. The cell becomes text, shown as written. A
     * formula is left alone: a detail never goes inside one.
     *
     * @param  array{row: int, col: int, value: string, x: array<string, mixed>|null}  $edit
     * @param  array<string, string>  $fill
     * @return array{row: int, col: int, value: string, x: array<string, mixed>|null, text?: bool}
     */
    private static function filled(array $edit, array $fill): array
    {
        if (str_starts_with($edit['value'], '=') || preg_match(self::PLACEHOLDER, $edit['value']) !== 1) {
            return $edit;
        }

        $value = (string) preg_replace_callback(self::PLACEHOLDER, fn (array $m) => $fill[$m[1]] ?? '['.str_replace('_', ' ', ucfirst($m[1])).']', $edit['value']);

        return [...$edit, 'value' => $value, 'x' => [...($edit['x'] ?? []), 'number_format' => 'text'], 'text' => true];
    }

    /**
     * @param  array<int|string, mixed>  $allowed  a list of choices, or a lowest and a highest
     * @return array<string, mixed>
     */
    private function allowedRule(int $from, int $to, int $col, array $allowed): array
    {
        $place = ['id' => (string) Str::uuid(), 'row' => $from, 'col' => $col, 'row2' => $to, 'col2' => $col];

        return array_is_list($allowed)
            ? [...$place, 'type' => 'list', 'items' => implode(', ', $allowed)]
            : [...$place, 'type' => 'number', ...array_filter($allowed, fn ($value) => $value !== null)];
    }
}
