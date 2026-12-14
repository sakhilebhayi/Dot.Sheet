<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\User;
use App\Services\RangeText;
use App\Services\StructureVersion;
use App\Services\TemplateCatalogue;
use App\Services\WorkbookBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T7 QA (F9): a date typed into a cell shown as a date is kept as a date, so the templates' date logic (late,
 * overdue, the year, days between) works on what people actually type, not only on serial numbers.
 */
class TypedDatesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($this->owner);
    }

    private function make(string $key): Spreadsheet
    {
        return app(WorkbookBuilder::class)->build(app(TemplateCatalogue::class)->find($key), 'Test', $this->owner, null);
    }

    private function tab(Spreadsheet $spreadsheet, string $name): SheetTab
    {
        return $spreadsheet->sheetTabs()->where('name', $name)->sole();
    }

    /**
     * @param  array<string, string>  $values  reference => value
     * @param  array<string, mixed>|null  $formatting  given, every edit sets it
     */
    private function type(SheetTab $tab, array $values, ?array $formatting = null): void
    {
        $edits = [];
        foreach ($values as $reference => $value) {
            $area = RangeText::parse($reference);
            $edits[] = ['row' => $area['r1'], 'col' => $area['c1'], 'value' => $value, ...($formatting === null ? [] : ['x' => $formatting])];
        }
        $base = "/spreadsheets/{$tab->spreadsheet_id}/tabs/{$tab->id}";
        $this->getJson("{$base}/sheet")->assertOk();
        $this->postJson("{$base}/cells", ['version' => StructureVersion::current($tab->spreadsheet_id), 'edits' => $edits])->assertOk();
    }

    private function cell(SheetTab $tab, string $reference): ?Cell
    {
        $area = RangeText::parse($reference);

        return Cell::where('sheet_tab_id', $tab->id)->where('row_index', $area['r1'])->where('col_index', $area['c1'])->first();
    }

    private function shown(SheetTab $tab, string $reference): ?string
    {
        $this->getJson("/spreadsheets/{$tab->spreadsheet_id}/tabs/{$tab->id}/sheet")->assertOk();

        return $this->cell($tab, $reference)?->computed_value;
    }

    private function serial(string $date): string
    {
        return (string) (int) Carbon::parse('1899-12-30')->diffInDays(Carbon::parse($date));
    }

    /** @return array<string, array{0: string}> */
    public static function writtenDates(): array
    {
        return ['year first' => ['2026-03-05'], 'day first with slashes' => ['5/3/2026'], 'two-digit day and month' => ['05/03/2026'], 'with spaces around' => [' 2026-03-05 ']];
    }

    #[DataProvider('writtenDates')]
    public function test_a_date_typed_into_a_date_cell_is_kept_as_a_date(string $typed): void
    {
        $tab = $this->tab($this->make('task-tracker'), 'Tasks');
        $this->type($tab, ['D2' => $typed]);

        $this->assertSame(['number_format' => 'date'], array_intersect_key((array) $this->cell($tab, 'D2')->formatting, ['number_format' => 1]));
        $this->assertSame($this->serial('2026-03-05'), $this->cell($tab, 'D2')->raw_value);
    }

    public function test_only_cells_shown_as_dates_change_and_impossible_dates_stay_as_typed(): void
    {
        $tab = $this->tab($this->make('task-tracker'), 'Tasks');
        $this->type($tab, ['D2' => '2026-02-30', 'D3' => '31/12/99', 'D4' => 'next week']);
        $this->assertSame('2026-02-30', $this->cell($tab, 'D2')->raw_value);
        $this->assertSame('31/12/99', $this->cell($tab, 'D3')->raw_value);
        $this->assertSame('next week', $this->cell($tab, 'D4')->raw_value);

        // A plain cell, and one shown as text, keep exactly what was typed.
        $this->type($tab, ['K10' => '2026-03-05']);
        $this->assertSame('2026-03-05', $this->cell($tab, 'K10')->raw_value);
        $this->type($tab, ['K11' => '2026-03-05'], ['number_format' => 'text']);
        $this->assertSame('2026-03-05', $this->cell($tab, 'K11')->raw_value);

        // A formula in a date cell is a formula.
        $this->type($tab, ['D5' => '=DATE(2026,3,5)']);
        $this->assertSame('=DATE(2026,3,5)', $this->cell($tab, 'D5')->formula);
    }

    public function test_the_task_tracker_flags_a_typed_past_due_date_as_overdue(): void
    {
        $spreadsheet = $this->make('task-tracker');
        $tasks = $this->tab($spreadsheet, 'Tasks');
        $this->type($tasks, ['D2' => '2020-01-15', 'E2' => 'In progress', 'D3' => '15/1/2099', 'E3' => 'In progress']);

        $this->assertSame('Overdue', $this->shown($tasks, 'F2'));
        $this->assertSame('', (string) $this->shown($tasks, 'F3'));
    }

    public function test_the_invoice_register_works_out_due_dates_and_overdue_from_typed_dates(): void
    {
        $spreadsheet = $this->make('invoice-register');
        $invoices = $this->tab($spreadsheet, 'Invoices');
        $this->type($invoices, ['C2' => '2020-01-01', 'D2' => '30', 'F2' => '200', 'G2' => '50']);

        $this->assertSame($this->serial('2020-01-31'), $this->shown($invoices, 'E2'));
        $this->assertSame('Overdue', $this->shown($invoices, 'I2'));
    }

    public function test_the_income_and_expense_register_finds_the_year_from_typed_dates(): void
    {
        $spreadsheet = $this->make('income-and-expense-register');
        $register = $this->tab($spreadsheet, 'Register');
        $this->type($register, ['A2' => '2026-03-05', 'B2' => 'Income', 'C2' => 'Sales', 'F2' => '1150', 'G2' => 'Yes']);

        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('2026', $this->shown($summary, 'B9'));
        $this->assertEqualsWithDelta(1000, (float) $this->shown($summary, 'B21'), 0.0001, 'March income');
    }
}
