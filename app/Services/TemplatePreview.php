<?php

namespace App\Services;

use App\Models\NamedRange;
use App\Services\InfoDot\CompanyCard;

/**
 * What a blueprint will make, laid out as the sheets it builds, for the template preview (connected template library
 * T5). It reads the blueprint array the way WorkbookBuilder does and builds nothing: no workbook, no cells, no rows.
 *
 * A table shows its heading row and its first two rows: a formula column shows the formula as it will be written in
 * that row, a column with allowed values shows them, and the rest is left blank for the person's own figures. A cell
 * that names a company detail shows the readable placeholder a workbook starts with, such as [Company name].
 */
class TemplatePreview
{
    /** How much of a sheet the preview draws; a note says when there is more. */
    public const MAX_ROWS = 24;

    public const MAX_COLUMNS = 12;

    /** Table rows drawn under the heading. */
    private const TABLE_ROWS_SHOWN = 2;

    /**
     * @param  array<string, mixed>  $blueprint
     * @return list<array{name: string, color: string|null, letters: list<string>, rows: list<array{number: int, cells: list<array{text: string, kind: string}>}>, more_rows: int, more_columns: int, table_rows: int|null, charts: list<string>}>
     */
    public function sheets(array $blueprint): array
    {
        return array_map(fn (array $sheet) => $this->sheet($sheet), $blueprint['sheets']);
    }

    /**
     * @param  array<string, mixed>  $sheet
     * @return array{name: string, color: string|null, letters: list<string>, rows: list<array{number: int, cells: list<array{text: string, kind: string}>}>, more_rows: int, more_columns: int, table_rows: int|null, charts: list<string>}
     */
    private function sheet(array $sheet): array
    {
        /** @var array<int, array<int, array{text: string, kind: string}>> $grid row => col => cell */
        $grid = [];
        $placeholders = CompanyCard::fill(null);

        foreach ($sheet['cells'] ?? [] as $reference => $cell) {
            $area = RangeText::parse((string) $reference);
            if ($area === null) {
                continue;
            }
            $value = (string) (is_array($cell) ? $cell['v'] : $cell);
            $grid[$area['r1']][$area['c1']] = str_starts_with($value, '=')
                ? ['text' => $value, 'kind' => 'formula']
                : ['text' => (string) preg_replace_callback(WorkbookBuilder::PLACEHOLDER, fn (array $m) => $placeholders[$m[1]] ?? $m[0], $value), 'kind' => 'text'];
        }

        $tableRows = null;
        if (isset($sheet['table'])) {
            $top = (int) ($sheet['table']['at'] ?? 0);
            $tableRows = (int) $sheet['table']['rows'];
            foreach ($sheet['table']['columns'] as $col => $column) {
                $grid[$top][$col] = ['text' => (string) $column['heading'], 'kind' => 'heading'];
                for ($row = $top + 1; $row <= $top + min(self::TABLE_ROWS_SHOWN, $tableRows); $row++) {
                    $grid[$row][$col] = match (true) {
                        isset($column['formula']) => ['text' => str_replace('{r}', (string) ($row + 1), $column['formula']), 'kind' => 'formula'],
                        isset($column['allowed']) => ['text' => $this->allowed($column['allowed']), 'kind' => 'allowed'],
                        default => ['text' => '', 'kind' => 'blank'],
                    };
                }
            }
        }

        foreach ($sheet['allowed'] ?? [] as $range => $choices) {
            $area = RangeText::parse((string) $range);
            if ($area !== null && ! isset($grid[$area['r1']][$area['c1']])) {
                $grid[$area['r1']][$area['c1']] = ['text' => $this->allowed($choices), 'kind' => 'allowed'];
            }
        }

        $lastRow = $grid === [] ? 0 : max(array_keys($grid));
        $lastCol = 0;
        foreach ($grid as $cols) {
            $lastCol = max($lastCol, max(array_keys($cols)));
        }
        $rowsShown = min($lastRow + 1, self::MAX_ROWS);
        $colsShown = min($lastCol + 1, self::MAX_COLUMNS);

        $rows = [];
        for ($row = 0; $row < $rowsShown; $row++) {
            $cells = [];
            for ($col = 0; $col < $colsShown; $col++) {
                $cells[] = $grid[$row][$col] ?? ['text' => '', 'kind' => 'blank'];
            }
            $rows[] = ['number' => $row + 1, 'cells' => $cells];
        }

        return [
            'name' => (string) $sheet['name'],
            'color' => $sheet['color'] ?? null,
            'letters' => array_map(fn (int $col) => NamedRange::colIndexToLetter($col), range(0, max(0, $colsShown - 1))),
            'rows' => $rows,
            'more_rows' => max(0, $lastRow + 1 - $rowsShown),
            'more_columns' => max(0, $lastCol + 1 - $colsShown),
            'table_rows' => $tableRows,
            'charts' => array_values(array_map(fn (array $chart) => (string) $chart['title'], $sheet['charts'] ?? [])),
        ];
    }

    /** @param  array<int|string, mixed>  $allowed  a list of choices, or a lowest and a highest */
    private function allowed(array $allowed): string
    {
        if (array_is_list($allowed)) {
            return implode(', ', array_map('strval', $allowed));
        }

        $min = $allowed['min'] ?? null;
        $max = $allowed['max'] ?? null;

        return match (true) {
            $min !== null && $max !== null => $min.' to '.$max,
            $min !== null => $min.' or more',
            $max !== null => 'up to '.$max,
            default => '',
        };
    }
}
