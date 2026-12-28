<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\ChartConfig;
use App\Models\NamedRange;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Services\Formula\FunctionCatalogue;
use App\Services\InfoDot\CompanyCard;
use App\Services\RangeText;
use App\Services\StructureVersion;
use App\Services\TemplateCatalogue;
use App\Services\WorkbookBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkbookTemplatesTest extends TestCase
{
    use RefreshDatabase;

    /** The blueprints added with the template standard (W4). */
    private const NEW_TEMPLATES = ['customer-register', 'supplier-register', 'procurement-tracker', 'performance-dashboard', 'risk-register',
        'fixed-asset-register', 'start-up-costs', 'monthly-budget', 'employee-register',
        // T6 of the connected template library.
        'marketing-tracker', 'stock-movement-log', 'income-and-expense-register',
        // Customer acquisition C5.
        'lead-sheet', 'new-customer-cost-calculator'];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($this->owner);
    }

    /** @return array<string, array{0: string}> */
    public static function templates(): array
    {
        $keys = array_map(fn (string $file) => basename($file, '.php'), glob(dirname(__DIR__, 2).'/resources/templates/*.php') ?: []);

        return array_combine($keys, array_map(fn (string $key) => [$key], $keys));
    }

    private function make(string $key): Spreadsheet
    {
        return app(WorkbookBuilder::class)->build(app(TemplateCatalogue::class)->find($key), 'Test', $this->owner, null);
    }

    private function tab(Spreadsheet $spreadsheet, string $name): SheetTab
    {
        return $spreadsheet->sheetTabs()->where('name', $name)->sole();
    }

    /** @param array<string, string> $values reference => value */
    private function fillIn(SheetTab $tab, array $values): void
    {
        $edits = [];
        foreach ($values as $reference => $value) {
            $area = RangeText::parse($reference);
            $edits[] = ['row' => $area['r1'], 'col' => $area['c1'], 'value' => $value];
        }
        $base = "/spreadsheets/{$tab->spreadsheet_id}/tabs/{$tab->id}";
        $this->getJson("{$base}/sheet")->assertOk();
        $this->postJson("{$base}/cells", ['version' => StructureVersion::current($tab->spreadsheet_id), 'edits' => $edits])->assertOk();
    }

    private function shown(SheetTab $tab, string $reference): ?string
    {
        $this->getJson("/spreadsheets/{$tab->spreadsheet_id}/tabs/{$tab->id}/sheet")->assertOk();
        $area = RangeText::parse($reference);

        return Cell::where('sheet_tab_id', $tab->id)->where('row_index', $area['r1'])->where('col_index', $area['c1'])->value('computed_value');
    }

    private function serial(string $date): int
    {
        return (int) Carbon::parse('1899-12-30')->diffInDays(Carbon::parse($date));
    }

    #[DataProvider('templates')]
    public function test_every_template_builds_and_shows_no_errors_while_empty(string $key): void
    {
        $spreadsheet = $this->make($key);

        foreach ($spreadsheet->sheetTabs as $tab) {
            $this->getJson("/spreadsheets/{$spreadsheet->id}/tabs/{$tab->id}/sheet")->assertOk();
        }

        $errors = Cell::where('spreadsheet_id', $spreadsheet->id)->where(fn ($query) => $query->whereNotNull('formula_error')->orWhere('computed_value', 'like', '#%'))
            ->get(['sheet_tab_id', 'row_index', 'col_index', 'formula', 'computed_value']);
        $this->assertCount(0, $errors, $errors->take(3)->toJson());
        $this->assertGreaterThan(0, Cell::where('spreadsheet_id', $spreadsheet->id)->whereNotNull('formula')->count(), 'a template holds working formulas');
    }

    #[DataProvider('templates')]
    public function test_no_template_invents_a_figure(string $key): void
    {
        $spreadsheet = $this->make($key);
        $template = app(TemplateCatalogue::class)->find($key);

        // Headings and labels are text. The one kind of number a template may carry is a published rate, in a labelled
        // cell the blueprint names under `rates`, so the person can see it and change it.
        $typed = Cell::where('cells.spreadsheet_id', $spreadsheet->id)->whereNull('formula')
            ->join('sheet_tabs', 'sheet_tabs.id', '=', 'cells.sheet_tab_id')
            ->get(['sheet_tabs.name', 'cells.row_index', 'cells.col_index', 'cells.raw_value'])
            ->filter(fn ($cell) => is_numeric($cell->raw_value))
            ->reject(fn ($cell) => $key === 'attendance-register' && (int) $cell->raw_value >= 1 && (int) $cell->raw_value <= 31)
            ->map(fn ($cell) => $cell->name.'!'.NamedRange::colIndexToLetter($cell->col_index).($cell->row_index + 1))
            ->sort()->values()->all();

        $rates = $template['rates'] ?? [];
        sort($rates);
        $this->assertSame($rates, $typed);
    }

    public function test_the_published_rates_are_the_vat_rate(): void
    {
        foreach (app(TemplateCatalogue::class)->all() as $key => $template) {
            foreach ($template['rates'] ?? [] as $place) {
                [$sheet, $reference] = explode('!', $place);
                $cells = collect($template['sheets'])->firstWhere('name', $sheet)['cells'];
                $this->assertSame('0.15', $cells[$reference]['v'], "{$key} {$place}");
                $label = $cells[preg_replace('/^[A-Z]+/', 'A', $reference)];
                $this->assertStringContainsString('VAT rate', is_array($label) ? $label['v'] : $label, "{$key} {$place} is labelled");
            }
        }
    }

    #[DataProvider('templates')]
    public function test_every_template_is_described_for_the_page(string $key): void
    {
        $template = app(TemplateCatalogue::class)->find($key);

        $this->assertSame($key, $template['key']);
        $this->assertContains($template['group'], TemplateCatalogue::GROUPS);
        $this->assertNotSame('', $template['title']);
        $this->assertNotSame('', $template['summary']);
        $this->assertNotEmpty($template['words']);
    }

    #[DataProvider('templates')]
    public function test_every_template_carries_the_full_template_standard(string $key): void
    {
        $standard = app(TemplateCatalogue::class)->all()[$key]['standard'] ?? null;

        $this->assertIsArray($standard);
        $this->assertSame(TemplateCatalogue::STANDARD, array_keys($standard));
        $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $standard['version']);
        $this->assertSame(TemplateCatalogue::PUBLISHED, $standard['status']);
        $this->assertSame('InfoDot library', $standard['owner']);
        $this->assertSame(Carbon::parse($standard['reviewed_on'])->addMonthsNoOverflow(12)->toDateString(), $standard['review_due_on']);
        $this->assertArrayHasKey($standard['jurisdiction'], TemplateCatalogue::JURISDICTIONS);
        $this->assertNotSame('', $standard['qa_status']);
        $this->assertTrue(array_is_list($standard['processes']));
        foreach ($standard['processes'] as $slug) {
            $this->assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug);
        }
        $this->assertSame([], array_diff($standard['stages'], TemplateCatalogue::STAGES));
        $this->assertTrue($standard['notice'] === null || (is_string($standard['notice']) && $standard['notice'] !== ''));
        $this->assertFalse($standard['sample_data']);
    }

    #[DataProvider('templates')]
    public function test_company_details_appear_only_as_text_and_show_a_placeholder_until_filled(string $key): void
    {
        $template = app(TemplateCatalogue::class)->all()[$key];
        $named = [];
        foreach ($template['sheets'] as $sheet) {
            foreach ($sheet['cells'] ?? [] as $cell) {
                $value = (string) (is_array($cell) ? $cell['v'] : $cell);
                if (preg_match_all(WorkbookBuilder::PLACEHOLDER, $value, $m) > 0) {
                    $this->assertStringStartsNotWith('=', $value, 'a company detail never goes inside a formula');
                    $named = [...$named, ...$m[1]];
                }
            }
        }
        $this->assertSame([], array_diff($named, array_keys(CompanyCard::FIELDS)));

        $spreadsheet = $this->make($key);
        $this->assertSame(0, Cell::where('spreadsheet_id', $spreadsheet->id)->where(fn ($q) => $q->where('raw_value', 'like', '%{{%')->orWhere('formula', 'like', '%{{%'))->count());
    }

    public function test_the_new_business_templates_use_only_functions_the_formula_help_documents(): void
    {
        foreach (self::NEW_TEMPLATES as $key) {
            $spreadsheet = $this->make($key);
            $formulas = Cell::where('spreadsheet_id', $spreadsheet->id)->whereNotNull('formula')->pluck('formula');
            $this->assertNotEmpty($formulas);
            foreach ($formulas as $formula) {
                preg_match_all('/([A-Z][A-Z0-9.]*)\(/', (string) preg_replace('/"[^"]*"/', '', $formula), $m);
                // TODAY works and is explained, but the help lists only functions whose example always gives the same answer.
                foreach (array_diff($m[1], ['TODAY']) as $function) {
                    $this->assertNotNull(FunctionCatalogue::find($function), "{$key}: {$function} in {$formula}");
                }
            }
        }
    }

    public function test_a_business_template_heads_its_summary_with_the_company_name_placeholder(): void
    {
        $tab = $this->tab($this->make('risk-register'), 'Summary');

        $cell = Cell::where('sheet_tab_id', $tab->id)->where('row_index', 0)->where('col_index', 0)->sole();
        $this->assertSame('[Company name]', $cell->raw_value);
        $this->assertNull($cell->formula);
        $this->assertSame('text', $cell->formatting['number_format']);
    }

    public function test_a_built_workbook_has_only_its_own_sheets_in_order(): void
    {
        $spreadsheet = $this->make('expense-tracker');

        $this->assertSame(['Expenses', 'Summary'], $spreadsheet->sheetTabs()->orderBy('sort_order')->pluck('name')->all());
        $this->assertSame($this->owner->id, $spreadsheet->owner_id);
    }

    public function test_the_expense_tracker_totals_and_works_out_vat(): void
    {
        $spreadsheet = $this->make('expense-tracker');
        $tab = $this->tab($spreadsheet, 'Expenses');
        $this->fillIn($tab, ['C2' => 'Rent', 'E2' => '1150', 'F2' => 'Yes', 'C3' => 'Rent', 'E3' => '850', 'F3' => 'No', 'C4' => 'Fuel and transport', 'E4' => '500']);

        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertEqualsWithDelta(150, (float) $this->shown($tab, 'G2'), 0.0001);
        $this->assertSame('', (string) $this->shown($tab, 'G3'));
        $this->assertSame('2000', $this->shown($summary, 'B5'));
        $this->assertSame('500', $this->shown($summary, 'B8'));
        $this->assertSame('2500', $this->shown($summary, 'B14'));
        $this->assertSame('0.8', $this->shown($summary, 'C5'));
    }

    public function test_the_sales_tracker_counts_only_won_deals_for_each_rep(): void
    {
        $spreadsheet = $this->make('sales-tracker');
        $this->fillIn($this->tab($spreadsheet, 'Sales'), ['B2' => 'Thandi', 'E2' => '2', 'F2' => '100', 'H2' => 'Won', 'B3' => 'Thandi', 'E3' => '5', 'F3' => '100', 'H3' => 'Lost']);
        $byRep = $this->tab($spreadsheet, 'By rep');
        $this->fillIn($byRep, ['A5' => 'Thandi', 'D5' => '400']);

        $this->assertSame('200', $this->shown($byRep, 'B5'));
        $this->assertSame('1', $this->shown($byRep, 'C5'));
        $this->assertSame('0.5', $this->shown($byRep, 'E5'));
    }

    public function test_the_stock_register_values_stock_and_flags_what_to_reorder(): void
    {
        $spreadsheet = $this->make('stock-register');
        $stock = $this->tab($spreadsheet, 'Stock');
        $this->fillIn($stock, ['B2' => 'Bolts', 'D2' => '10', 'E2' => '4', 'F2' => '5', 'B3' => 'Nuts', 'D3' => '2', 'E3' => '50', 'F3' => '5']);

        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('Reorder', $this->shown($stock, 'H2'));
        $this->assertSame('OK', $this->shown($stock, 'H3'));
        $this->assertSame('2', $this->shown($summary, 'B3'));
        $this->assertSame('140', $this->shown($summary, 'B4'));
        $this->assertSame('1', $this->shown($summary, 'B5'));
    }

    public function test_the_attendance_register_counts_each_kind_of_day(): void
    {
        $register = $this->tab($this->make('attendance-register'), 'Register');
        $this->fillIn($register, ['A2' => 'Sipho', 'C2' => 'P', 'D2' => 'P', 'E2' => 'A', 'F2' => 'L', 'AG2' => 'S']);

        $this->assertSame('2', $this->shown($register, 'AH2'));
        $this->assertSame('1', $this->shown($register, 'AI2'));
        $this->assertSame('1', $this->shown($register, 'AJ2'));
        $this->assertSame('1', $this->shown($register, 'AK2'));
    }

    public function test_the_leave_tracker_counts_working_days_and_only_approved_annual_leave(): void
    {
        $spreadsheet = $this->make('leave-tracker');
        $leave = $this->tab($spreadsheet, 'Leave');
        // Monday 2 November to Friday 13 November 2026 is ten working days.
        $this->fillIn($leave, ['A2' => 'Sipho', 'B2' => 'Annual', 'C2' => (string) $this->serial('2026-11-02'), 'D2' => (string) $this->serial('2026-11-13'), 'F2' => 'Approved',
            'A3' => 'Sipho', 'B3' => 'Annual', 'C3' => (string) $this->serial('2026-12-01'), 'D3' => (string) $this->serial('2026-12-01'), 'F3' => 'Requested']);
        $balances = $this->tab($spreadsheet, 'Balances');
        $this->fillIn($balances, ['A2' => 'Sipho', 'B2' => '15']);

        $this->assertSame('10', $this->shown($leave, 'E2'));
        $this->assertSame('10', $this->shown($balances, 'C2'));
        $this->assertSame('5', $this->shown($balances, 'D2'));
    }

    public function test_the_project_budget_shows_what_is_left_and_an_overrun(): void
    {
        $budget = $this->tab($this->make('project-budget'), 'Budget');
        $this->fillIn($budget, ['C2' => '1000', 'D2' => '200', 'E2' => '300', 'C3' => '100', 'E3' => '150']);

        $this->assertSame('500', $this->shown($budget, 'F2'));
        $this->assertSame('-50', $this->shown($budget, 'F3'));
        $this->assertSame('1.5', $this->shown($budget, 'G3'));
        $this->assertSame('450', $this->shown($budget, 'I5'));
    }

    public function test_the_task_tracker_flags_late_work_but_not_finished_work(): void
    {
        $spreadsheet = $this->make('task-tracker');
        $tasks = $this->tab($spreadsheet, 'Tasks');
        $this->fillIn($tasks, ['D2' => '40000', 'E2' => 'In progress', 'D3' => '40000', 'E3' => 'Done', 'D4' => '60000', 'E4' => 'In progress']);

        $this->assertSame('Overdue', $this->shown($tasks, 'F2'));
        $this->assertSame('', (string) $this->shown($tasks, 'F3'));
        $this->assertSame('', (string) $this->shown($tasks, 'F4'));
        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('2', $this->shown($summary, 'B4'));
        $this->assertSame('1', $this->shown($summary, 'B8'));
    }

    public function test_the_financial_summary_carries_through_to_net_profit(): void
    {
        $summary = $this->tab($this->make('financial-summary'), 'Summary');
        $this->fillIn($summary, ['B2' => '1000', 'B3' => '100', 'B5' => '400', 'B8' => '200', 'C2' => '500']);

        $this->assertSame('1100', $this->shown($summary, 'B4'));
        $this->assertSame('700', $this->shown($summary, 'B6'));
        $this->assertSame('500', $this->shown($summary, 'B15'));
        $this->assertSame('1000', $this->shown($summary, 'N15'));
        $this->assertSame('1', $this->shown($summary, 'C7'));
    }

    public function test_the_cash_flow_opens_each_month_on_the_last_one_s_close(): void
    {
        $forecast = $this->tab($this->make('cash-flow'), 'Forecast');
        $this->fillIn($forecast, ['B2' => '1000', 'B4' => '500', 'B9' => '200', 'C4' => '100']);

        $this->assertSame('1300', $this->shown($forecast, 'B16'));
        $this->assertSame('1300', $this->shown($forecast, 'C2'));
        $this->assertSame('1400', $this->shown($forecast, 'C16'));
        $this->assertSame('1400', $this->shown($forecast, 'M16'));
    }

    public function test_the_invoice_register_knows_paid_open_and_overdue(): void
    {
        $spreadsheet = $this->make('invoice-register');
        $invoices = $this->tab($spreadsheet, 'Invoices');
        $this->fillIn($invoices, [
            'C2' => '40000', 'D2' => '30', 'F2' => '100', 'G2' => '100',
            'C3' => '40000', 'D3' => '30', 'F3' => '200', 'G3' => '50',
            'C4' => '60000', 'D4' => '30', 'F4' => '300',
        ]);

        $this->assertSame('40030', $this->shown($invoices, 'E2'));
        $this->assertSame('Paid', $this->shown($invoices, 'I2'));
        $this->assertSame('Overdue', $this->shown($invoices, 'I3'));
        $this->assertSame('Open', $this->shown($invoices, 'I4'));
        $owed = $this->tab($spreadsheet, 'Owed');
        $this->assertSame('300', $this->shown($owed, 'B3'));
        $this->assertSame('150', $this->shown($owed, 'B4'));
        $this->assertSame('450', $this->shown($owed, 'B5'));
    }

    public function test_equipment_hours_work_out_standby_availability_and_utilisation(): void
    {
        $spreadsheet = $this->make('equipment-hours');
        $hours = $this->tab($spreadsheet, 'Hours');
        $this->fillIn($hours, ['B2' => 'T-01', 'E2' => '10', 'F2' => '6', 'G2' => '2', 'B3' => 'T-01', 'E3' => '10', 'F3' => '8', 'G3' => '0']);
        $unit = $this->tab($spreadsheet, 'By equipment');
        $this->fillIn($unit, ['A2' => 'T-01']);

        $this->assertSame('2', $this->shown($hours, 'H2'));
        $this->assertSame('20', $this->shown($unit, 'B2'));
        $this->assertSame('14', $this->shown($unit, 'C2'));
        $this->assertSame('0.9', $this->shown($unit, 'E2'));
        $this->assertEqualsWithDelta(14 / 18, (float) $this->shown($unit, 'F2'), 0.0001);
    }

    public function test_the_production_log_totals_by_section(): void
    {
        $spreadsheet = $this->make('production-log');
        $shifts = $this->tab($spreadsheet, 'Shifts');
        $this->fillIn($shifts, ['C2' => 'North', 'D2' => '100', 'E2' => '90', 'F2' => '4', 'C3' => 'North', 'D3' => '50', 'E3' => '40']);
        $sections = $this->tab($spreadsheet, 'By section');
        $this->fillIn($sections, ['A4' => 'North']);

        $this->assertSame('25', $this->shown($shifts, 'G2'));
        $this->assertSame('150', $this->shown($sections, 'B4'));
        $this->assertSame('130', $this->shown($sections, 'C14'));
    }

    public function test_the_incident_register_follows_each_action(): void
    {
        $spreadsheet = $this->make('incident-register');
        $incidents = $this->tab($spreadsheet, 'Incidents');
        $this->fillIn($incidents, [
            'B2' => 'Shaft', 'C2' => 'Near miss', 'H2' => '40000', 'I2' => '40001',
            'B3' => 'Plant', 'C3' => 'Near miss', 'H3' => '40000',
            'B4' => 'Yard', 'C4' => 'First aid', 'H4' => '60000',
        ]);

        $this->assertSame('Closed', $this->shown($incidents, 'J2'));
        $this->assertSame('Overdue', $this->shown($incidents, 'J3'));
        $this->assertSame('Open', $this->shown($incidents, 'J4'));
        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('2', $this->shown($summary, 'B3'));
        $this->assertSame('1', $this->shown($summary, 'B10'));
        $this->assertSame('1', $this->shown($summary, 'B11'));
    }

    public function test_the_maintenance_schedule_says_when_a_job_is_due(): void
    {
        $schedule = $this->tab($this->make('maintenance-schedule'), 'Schedule');
        $today = $this->serial(now()->toDateString());
        $this->fillIn($schedule, ['C2' => '30', 'D2' => (string) ($today - 40), 'C3' => '30', 'D3' => (string) ($today - 25), 'C4' => '30', 'D4' => (string) $today]);

        $this->assertSame('Overdue', $this->shown($schedule, 'G2'));
        $this->assertSame('Due soon', $this->shown($schedule, 'G3'));
        $this->assertSame('OK', $this->shown($schedule, 'G4'));
    }

    public function test_the_household_budget_shows_what_is_left(): void
    {
        $budget = $this->tab($this->make('household-budget'), 'Budget');
        $this->fillIn($budget, ['B4' => '1000', 'C4' => '1000', 'B9' => '300', 'C9' => '350']);

        $this->assertSame('700', $this->shown($budget, 'B21'));
        $this->assertSame('650', $this->shown($budget, 'C21'));
        $this->assertSame('-50', $this->shown($budget, 'D9'));
    }

    public function test_the_customer_register_counts_customers_and_finds_records_due_for_a_check(): void
    {
        $spreadsheet = $this->make('customer-register');
        $customers = $this->tab($spreadsheet, 'Customers');
        $this->fillIn($customers, [
            'A2' => 'Acme', 'D2' => '0821234567', 'H2' => '1000', 'J2' => (string) $this->serial('2026-01-15'), 'K2' => 'Active',
            'A3' => 'Beta', 'H3' => '500', 'J3' => (string) $this->serial('2026-06-01'), 'K3' => 'On hold',
            'A4' => 'Gamma', 'H4' => '700', 'J4' => (string) $this->serial('2025-01-01'), 'K4' => 'Closed',
        ]);
        $summary = $this->tab($spreadsheet, 'Summary');
        $this->fillIn($summary, ['B9' => (string) $this->serial('2027-03-01')]);

        $this->assertSame((string) $this->serial('2027-01-15'), $this->shown($customers, 'L2'));
        $this->assertSame('0821234567', Cell::where('sheet_tab_id', $customers->id)->where('row_index', 1)->where('col_index', 3)->value('raw_value'));
        $this->assertSame('1', $this->shown($summary, 'B4'));
        $this->assertSame('1', $this->shown($summary, 'B5'));
        $this->assertSame('1', $this->shown($summary, 'B6'));
        $this->assertSame('1000', $this->shown($summary, 'B7'));
        $this->assertSame('1', $this->shown($summary, 'B10'));
    }

    public function test_the_supplier_register_scores_each_quarter_and_averages_each_supplier(): void
    {
        $spreadsheet = $this->make('supplier-register');
        $suppliers = $this->tab($spreadsheet, 'Suppliers');
        $this->fillIn($suppliers, ['A2' => 'Acme', 'J2' => 'Approved', 'A3' => 'Beta', 'J3' => 'On trial']);
        $scores = $this->tab($spreadsheet, 'Scores');
        $this->fillIn($scores, [
            'A2' => 'Acme', 'B2' => '2027 Q1', 'C2' => '4', 'D2' => '4', 'E2' => '5', 'F2' => '3',
            'A3' => 'Acme', 'B3' => '2027 Q2', 'C3' => '3', 'D3' => '3', 'E3' => '3', 'F3' => '2',
            'A4' => 'Beta', 'B4' => '2027 Q1', 'C4' => '4', 'D4' => '4', 'E4' => '4',
        ]);

        $this->assertSame('4', $this->shown($scores, 'G2'));
        $this->assertSame('Keep', $this->shown($scores, 'H2'));
        $this->assertSame('2.75', $this->shown($scores, 'G3'));
        $this->assertSame('Review', $this->shown($scores, 'H3'));
        $this->assertSame('', (string) $this->shown($scores, 'G4'), 'a quarter is scored only when all four are in');
        $this->assertSame('3.375', $this->shown($suppliers, 'K2'));
        $this->assertSame('', (string) $this->shown($suppliers, 'K3'));
        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('1', $this->shown($summary, 'B4'));
        $this->assertSame('1', $this->shown($summary, 'B5'));
        $this->assertSame('1', $this->shown($summary, 'B8'));
        $this->assertSame('1', $this->shown($summary, 'B10'));
    }

    public function test_the_procurement_tracker_follows_an_order_to_payment_with_vat_from_its_rate_cell(): void
    {
        $spreadsheet = $this->make('procurement-tracker');
        $orders = $this->tab($spreadsheet, 'Orders');
        $this->fillIn($orders, [
            'E2' => '3', 'G2' => '1000', 'J2' => '46000', 'K2' => '46002', 'M2' => 'Yes', 'N2' => '1150',
            'E3' => '1', 'G3' => '2000',
            'E4' => '2', 'G4' => '100', 'K4' => '46000', 'M4' => 'No',
            'E5' => '3', 'G5' => '200', 'J5' => '46010', 'K5' => '46005', 'M5' => 'Yes', 'N5' => '50',
        ]);
        $summary = $this->tab($spreadsheet, 'Summary');

        $this->assertSame('150', $this->shown($orders, 'H2'));
        $this->assertSame('1150', $this->shown($orders, 'I2'));
        $this->assertSame('2', $this->shown($orders, 'L2'));
        $this->assertSame('0', $this->shown($orders, 'L5'));
        $this->assertSame('Paid', $this->shown($orders, 'O2'));
        $this->assertSame('Waiting', $this->shown($orders, 'O3'));
        $this->assertSame('Check the invoice', $this->shown($orders, 'O4'));
        $this->assertSame('To pay', $this->shown($orders, 'O5'));
        $this->assertSame('3795', $this->shown($summary, 'B15'));
        $this->assertSame('1', $this->shown($summary, 'B16'));
        $this->assertSame('1', $this->shown($summary, 'B17'));
        $this->assertSame('180', $this->shown($summary, 'B18'));
        $this->assertSame('2', $this->shown($summary, 'B19'));
        $this->assertSame('1', $this->shown($summary, 'B20'));

        $this->fillIn($summary, ['B12' => '0.1']);
        $this->assertSame('100', $this->shown($orders, 'H2'));
    }

    public function test_the_performance_dashboard_works_out_profit_margins_and_progress_against_goals(): void
    {
        $spreadsheet = $this->make('performance-dashboard');
        $board = $this->tab($spreadsheet, 'Dashboard');
        $this->fillIn($board, ['B3' => '1000', 'C3' => '600', 'F3' => '300', 'K3' => '2', 'B4' => '500', 'C4' => '200', 'F4' => '400', 'B16' => '3000', 'K16' => '4']);

        $this->assertSame('400', $this->shown($board, 'D3'));
        $this->assertSame('0.4', $this->shown($board, 'E3'));
        $this->assertSame('100', $this->shown($board, 'G3'));
        $this->assertSame('0.1', $this->shown($board, 'H3'));
        $this->assertSame('-100', $this->shown($board, 'G4'));
        $this->assertSame('', (string) $this->shown($board, 'E5'), 'no margin without sales');
        $this->assertSame('1500', $this->shown($board, 'B15'));
        $this->assertSame('700', $this->shown($board, 'D15'));
        $this->assertSame('0', $this->shown($board, 'G15'));
        $this->assertEqualsWithDelta(700 / 1500, (float) $this->shown($board, 'E15'), 0.0001);
        $this->assertSame('0.5', $this->shown($board, 'B17'));
        $this->assertSame('0.5', $this->shown($board, 'K17'));
        $this->assertSame(['Sales by month', 'Net profit by month'], ChartConfig::where('spreadsheet_id', $spreadsheet->id)->orderBy('id')->pluck('title')->all());
    }

    public function test_the_risk_register_scores_likelihood_times_impact_and_counts_open_risks(): void
    {
        $spreadsheet = $this->make('risk-register');
        $risks = $this->tab($spreadsheet, 'Risks');
        $this->fillIn($risks, [
            'A2' => 'Key customer leaves', 'C2' => '4', 'D2' => '4', 'K2' => 'Open',
            'A3' => 'Fire', 'C3' => '2', 'D3' => '4', 'K3' => 'Closed',
            'A4' => 'Laptop stolen', 'C4' => '1', 'D4' => '2',
        ]);

        $this->assertSame('16', $this->shown($risks, 'E2'));
        $this->assertSame('High', $this->shown($risks, 'F2'));
        $this->assertSame('Medium', $this->shown($risks, 'F3'));
        $this->assertSame('Low', $this->shown($risks, 'F4'));
        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('1', $this->shown($summary, 'B5'));
        $this->assertSame('0', $this->shown($summary, 'B6'), 'a closed risk is not counted');
        $this->assertSame('1', $this->shown($summary, 'B7'));
        $this->assertSame('16', $this->shown($summary, 'B8'));
        $this->assertSame(['==', '==', '=='], array_column($risks->fresh()->layout['conditional_formatting_rules'], 'operator'));

        $answer = $this->postJson("/spreadsheets/{$risks->spreadsheet_id}/tabs/{$risks->id}/cells", ['version' => StructureVersion::current($risks->spreadsheet_id), 'edits' => [['row' => 5, 'col' => 2, 'value' => '6']]])->assertOk()->json();
        $this->assertNotEmpty($answer['refused'], 'likelihood runs from 1 to 5');
    }

    public function test_the_fixed_asset_register_depreciates_straight_line_from_the_useful_lives_typed_in(): void
    {
        $spreadsheet = $this->make('fixed-asset-register');
        $lives = $this->tab($spreadsheet, 'Lives');
        $this->fillIn($lives, ['B4' => (string) $this->serial('2027-01-01'), 'B7' => '3']);
        $assets = $this->tab($spreadsheet, 'Assets');
        $this->fillIn($assets, [
            'C2' => 'Computers and IT', 'E2' => (string) $this->serial('2026-01-01'), 'F2' => '30000', 'G2' => '0',
            'C3' => 'Computers and IT', 'E3' => (string) $this->serial('2020-01-01'), 'F3' => '9000', 'G3' => '900',
            'C4' => 'Office furniture and fittings', 'E4' => (string) $this->serial('2026-01-01'), 'F4' => '5000',
            'C5' => 'Computers and IT', 'E5' => (string) $this->serial('2026-01-01'), 'F5' => '1000', 'N5' => (string) $this->serial('2026-06-01'),
        ]);

        $years = 365 / 365.25;
        $this->assertSame('3', $this->shown($assets, 'H2'));
        $this->assertEqualsWithDelta(10000, (float) $this->shown($assets, 'I2'), 0.0001);
        $this->assertEqualsWithDelta($years, (float) $this->shown($assets, 'J2'), 0.0001);
        $this->assertEqualsWithDelta(10000 * $years, (float) $this->shown($assets, 'K2'), 0.001);
        $this->assertEqualsWithDelta(30000 - 10000 * $years, (float) $this->shown($assets, 'L2'), 0.001);
        $this->assertSame('In use', $this->shown($assets, 'M2'));
        $this->assertSame('8100', $this->shown($assets, 'K3'), 'never more than cost less residual value');
        $this->assertSame('900', $this->shown($assets, 'L3'));
        $this->assertSame('Fully depreciated', $this->shown($assets, 'M3'));
        $this->assertSame('', (string) $this->shown($assets, 'I4'), 'no depreciation until a useful life is typed in');
        $this->assertSame('In use', $this->shown($assets, 'M4'));
        $this->assertSame('Disposed', $this->shown($assets, 'M5'));
        $this->assertSame('44000', $this->shown($lives, 'B20'));
        $this->assertEqualsWithDelta(10000 * $years + 8100, (float) $this->shown($lives, 'B21'), 0.001);
        $this->assertEqualsWithDelta(44000 - 10000 * $years - 8100, (float) $this->shown($lives, 'B22'), 0.001);

        $this->fillIn($lives, ['B7' => '5']);
        $this->assertSame('6000', $this->shown($assets, 'I2'));
    }

    public function test_start_up_costs_add_up_and_carry_what_is_left_into_the_first_budget(): void
    {
        $spreadsheet = $this->make('start-up-costs');
        $costs = $this->tab($spreadsheet, 'Start-up costs');
        $budget = $this->tab($spreadsheet, 'First budget');
        $this->fillIn($budget, ['B4' => '1000', 'B9' => '2000']);
        $this->fillIn($costs, ['B6' => '1000', 'B10' => '4000', 'B22' => '0.1', 'B24' => '2', 'B29' => '10000']);

        $this->assertSame('5000', $this->shown($costs, 'B21'));
        $this->assertSame('500', $this->shown($costs, 'B23'));
        $this->assertSame('4000', $this->shown($costs, 'B25'));
        $this->assertSame('9500', $this->shown($costs, 'B26'));
        $this->assertSame('500', $this->shown($costs, 'B34'));
        $this->assertSame('Enough to start.', $this->shown($costs, 'A35'));
        $this->assertSame('4500', $this->shown($budget, 'B15'));
        $this->assertSame('3500', $this->shown($budget, 'B16'));
        $this->assertSame('3500', $this->shown($budget, 'C15'));
        $this->assertSame('3500', $this->shown($budget, 'M16'));
        $this->assertSame('3500', $this->shown($budget, 'B18'));
        $this->assertSame('-1000', $this->shown($budget, 'N14'));

        $this->fillIn($costs, ['B29' => '9000']);
        $this->assertSame('-500', $this->shown($costs, 'B34'));
        $this->assertStringStartsWith('Short of what is needed', (string) $this->shown($costs, 'A35'));
    }

    public function test_the_monthly_budget_compares_actual_with_budget_and_works_out_vat_from_its_rate_cell(): void
    {
        $budget = $this->tab($this->make('monthly-budget'), 'Budget');
        $this->fillIn($budget, [
            'B8' => '10000', 'C8' => '11500', 'F8' => 'Yes',
            'B12' => '4000', 'C12' => '2300', 'F12' => 'Yes',
            'B14' => '5000', 'C14' => '5000', 'F14' => 'No',
        ]);

        $this->assertSame('1500', $this->shown($budget, 'D8'));
        $this->assertSame('0.15', $this->shown($budget, 'E8'));
        $this->assertEqualsWithDelta(1500, (float) $this->shown($budget, 'G8'), 0.0001);
        $this->assertEqualsWithDelta(300, (float) $this->shown($budget, 'G12'), 0.0001);
        $this->assertSame('', (string) $this->shown($budget, 'G14'));
        $this->assertSame('', (string) $this->shown($budget, 'D13'), 'an empty line shows no difference');
        $this->assertSame('11500', $this->shown($budget, 'C10'));
        $this->assertSame('7300', $this->shown($budget, 'C23'));
        $this->assertSame('4200', $this->shown($budget, 'C24'));
        $this->assertSame('3200', $this->shown($budget, 'D24'));
        $this->assertEqualsWithDelta(1200, (float) $this->shown($budget, 'B29'), 0.0001);

        $this->fillIn($budget, ['B3' => '0']);
        $this->assertSame('0', $this->shown($budget, 'B29'));

        $answer = $this->postJson("/spreadsheets/{$budget->spreadsheet_id}/tabs/{$budget->id}/cells", ['version' => StructureVersion::current($budget->spreadsheet_id), 'edits' => [['row' => 8, 'col' => 5, 'value' => 'Maybe']]])->assertOk()->json();
        $this->assertNotEmpty($answer['refused'], 'VAT charged is Yes or No');
    }

    public function test_the_employee_register_keeps_leave_balances_and_asks_for_nothing_popia_rules_out(): void
    {
        $spreadsheet = $this->make('employee-register');
        $employees = $this->tab($spreadsheet, 'Employees');
        $this->fillIn($employees, ['B2' => 'Thandi', 'K2' => '15', 'L2' => '4', 'N2' => 'Active', 'B3' => 'Sipho', 'K3' => '10', 'L3' => '12', 'N3' => 'On notice']);

        $this->assertSame('11', $this->shown($employees, 'M2'));
        $this->assertSame('-2', $this->shown($employees, 'M3'));
        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('1', $this->shown($summary, 'B5'));
        $this->assertSame('1', $this->shown($summary, 'B6'));
        $this->assertSame('11', $this->shown($summary, 'B8'));
        $this->assertSame('A starting point, not legal advice.', Cell::where('sheet_tab_id', $summary->id)->where('row_index', 2)->where('col_index', 0)->value('raw_value'));

        $headings = Cell::where('sheet_tab_id', $employees->id)->where('row_index', 0)->pluck('raw_value')->implode(' | ');
        $this->assertDoesNotMatchRegularExpression('/\bID\b|identity|passport|race|health|medical|disab|religio|gender|birth|salary|bank/i', $headings);
        $this->assertSame('A starting point, not legal advice.', app(TemplateCatalogue::class)->find('employee-register')['standard']['notice']);
    }

    public function test_the_lead_sheet_says_who_may_get_marketing_and_what_is_late(): void
    {
        $spreadsheet = $this->make('lead-sheet');
        $leads = $this->tab($spreadsheet, 'Leads');
        $past = (string) $this->serial('2026-01-05');
        $this->fillIn($leads, [
            'A2' => 'Naledi', 'D2' => 'Introduction', 'F2' => 'Agreed to marketing', 'J2' => $past, 'K2' => 'Talking',
            'A3' => 'Pieter', 'D3' => 'Introduction', 'F3' => 'Customer of ours', 'J3' => $past, 'K3' => 'Bought', 'L3' => '1500',
            'A4' => 'Zanele', 'D4' => 'Visit', 'F4' => 'Said stop', 'J4' => $past, 'K4' => 'New',
            'A5' => 'Johan', 'D5' => 'Visit', 'F5' => 'No answer', 'K5' => 'New',
            'A6' => 'Ayesha', 'F6' => 'They asked us', 'J6' => (string) $this->serial('2099-01-05'), 'K6' => 'Price sent', 'L6' => '900',
            'A7' => 'Sipho',
        ]);

        // Asking you a question is not a yes to marketing, and no answer means no.
        $this->assertSame(['Yes', 'Yes', 'No', 'No', 'Ask first', 'Ask first'], array_map(fn (int $r) => $this->shown($leads, "H{$r}"), range(2, 7)));
        $this->assertSame(['Late', '', '', '', '', ''], array_map(fn (int $r) => (string) $this->shown($leads, "M{$r}"), range(2, 7)));

        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame(['2', '1', '1', '1', '0'], array_map(fn (int $r) => $this->shown($summary, "B{$r}"), range(5, 9)));
        $this->assertSame('1', $this->shown($summary, 'B10'));
        $this->assertSame('1500', $this->shown($summary, 'B11'), 'a price that was sent is not a sale');
        $this->assertSame(['2', '2', '2'], array_map(fn (int $r) => $this->shown($summary, "B{$r}"), [14, 15, 16]));
        $this->assertSame(['2', '1', '1500'], array_map(fn (string $c) => $this->shown($summary, "{$c}20"), ['B', 'C', 'D']));
        $this->assertSame('2', $this->shown($summary, 'B27'), 'visits');
    }

    public function test_the_new_customer_cost_calculator_counts_hours_and_never_guesses(): void
    {
        $spreadsheet = $this->make('new-customer-cost-calculator');
        $ways = $this->tab($spreadsheet, 'Ways');
        $hour = $this->tab($spreadsheet, 'Your hour');
        $this->fillIn($ways, [
            'A2' => 'Visits', 'D2' => '300', 'E2' => '10', 'G2' => '2', 'H2' => '5000', 'I2' => '2000',
            'A3' => 'Flyers', 'D3' => '800', 'G3' => '0', 'H3' => '0', 'I3' => '0',
            'A4' => 'Introductions', 'E4' => '4', 'G4' => '1',
        ]);

        $this->assertSame('Fill in your hour', $this->shown($ways, 'J2'), 'hours without a worth are not counted as nothing');
        $this->assertSame('', (string) $this->shown($ways, 'K2'));
        $this->assertSame('800', $this->shown($ways, 'J3'), 'no hours: the money alone');
        $this->assertSame('Fill in your hour', $this->shown($hour, 'B11'));

        $this->fillIn($hour, ['B5' => '150']);
        $this->assertSame('1800', $this->shown($ways, 'J2'));
        $this->assertSame('900', $this->shown($ways, 'K2'));
        $this->assertSame('1200', $this->shown($ways, 'L2'));
        $this->assertSame('', (string) $this->shown($ways, 'K3'), 'no customers yet: no cost for each, not an error');
        $this->assertSame('-800', $this->shown($ways, 'L3'));
        $this->assertSame('600', $this->shown($ways, 'K4'));
        $this->assertSame('', (string) $this->shown($ways, 'L4'), 'sales were not filled in');
        $this->assertSame('3200', $this->shown($hour, 'B11'));
        $this->assertEqualsWithDelta(1066.6667, (float) $this->shown($hour, 'B12'), 0.001);
    }

    public function test_the_marketing_tracker_works_out_cost_per_customer_return_and_each_channel(): void
    {
        $spreadsheet = $this->make('marketing-tracker');
        $campaigns = $this->tab($spreadsheet, 'Campaigns');
        $this->fillIn($campaigns, [
            'A2' => 'Winter flyers', 'B2' => 'Print and flyers', 'E2' => '1000', 'F2' => '1200', 'G2' => '40', 'H2' => '4', 'I2' => '6000',
            'A3' => 'Facebook week', 'B3' => 'Social media', 'E3' => '500', 'F3' => '400', 'G3' => '80', 'H3' => '0', 'I3' => '0',
        ]);

        $this->assertEqualsWithDelta(30, (float) $this->shown($campaigns, 'J2'), 0.0001);
        $this->assertEqualsWithDelta(300, (float) $this->shown($campaigns, 'K2'), 0.0001);
        $this->assertSame('', (string) $this->shown($campaigns, 'K3'), 'no customers yet: no cost per customer, not an error');
        $this->assertSame('Over budget', $this->shown($campaigns, 'L2'));
        $this->assertSame('Within budget', $this->shown($campaigns, 'L3'));

        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('1600', $this->shown($summary, 'B6'));
        $this->assertSame('4', $this->shown($summary, 'B8'));
        $this->assertEqualsWithDelta(400, (float) $this->shown($summary, 'B10'), 0.0001);
        $this->assertEqualsWithDelta(2.75, (float) $this->shown($summary, 'B11'), 0.0001);
        $this->assertSame('1', $this->shown($summary, 'B12'));
        // By channel: Social media is row 15, Print and flyers row 18.
        $this->assertSame('400', $this->shown($summary, 'B15'));
        $this->assertSame('80', $this->shown($summary, 'C15'));
        $this->assertSame('', (string) $this->shown($summary, 'F15'));
        $this->assertSame('1200', $this->shown($summary, 'B18'));
        $this->assertEqualsWithDelta(300, (float) $this->shown($summary, 'F18'), 0.0001);

        $answer = $this->postJson("/spreadsheets/{$campaigns->spreadsheet_id}/tabs/{$campaigns->id}/cells", ['version' => StructureVersion::current($campaigns->spreadsheet_id), 'edits' => [['row' => 3, 'col' => 1, 'value' => 'Billboards on the moon']]])->assertOk()->json();
        $this->assertNotEmpty($answer['refused'], 'the channel comes from the list');
    }

    public function test_the_stock_movement_log_works_out_what_is_on_hand_from_the_movements(): void
    {
        $spreadsheet = $this->make('stock-movement-log');
        $items = $this->tab($spreadsheet, 'Items');
        $this->fillIn($items, ['A2' => 'B10', 'B2' => 'Bolts', 'D2' => '20', 'I2' => '10', 'A3' => 'N10', 'B3' => 'Nuts', 'D3' => '5', 'I3' => '2']);
        $movements = $this->tab($spreadsheet, 'Movements');
        $this->fillIn($movements, [
            'B2' => 'B10', 'C2' => 'In', 'D2' => '30',
            'B3' => 'B10', 'C3' => 'Out', 'D3' => '35',
            'B4' => 'B10', 'C4' => 'Count correction', 'D4' => '-6',
            'B5' => 'N10', 'C5' => 'Out', 'D5' => '8',
            'B6' => 'X99', 'C6' => 'In', 'D6' => '1',
        ]);

        $this->assertSame('30', $this->shown($items, 'E2'));
        $this->assertSame('35', $this->shown($items, 'F2'));
        $this->assertSame('-6', $this->shown($items, 'G2'));
        $this->assertSame('9', $this->shown($items, 'H2'));
        $this->assertSame('Reorder', $this->shown($items, 'J2'));
        $this->assertSame('-3', $this->shown($items, 'H3'));
        $this->assertSame('Check the count', $this->shown($items, 'J3'));
        $this->assertSame('Bolts', $this->shown($movements, 'E2'));
        $this->assertSame('Code not on Items', $this->shown($movements, 'E6'));

        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('2', $this->shown($summary, 'B4'));
        $this->assertSame('5', $this->shown($summary, 'B5'));
        $this->assertSame('1', $this->shown($summary, 'B6'));
        $this->assertSame('1', $this->shown($summary, 'B7'));
        $this->assertSame('1', $this->shown($summary, 'B8'));
    }

    public function test_the_income_and_expense_register_takes_vat_out_from_its_rate_cell_and_totals_each_month(): void
    {
        $spreadsheet = $this->make('income-and-expense-register');
        $register = $this->tab($spreadsheet, 'Register');
        $this->fillIn($register, [
            'A2' => (string) $this->serial('2026-03-05'), 'B2' => 'Income', 'C2' => 'Sales', 'F2' => '1150', 'G2' => 'Yes',
            'A3' => (string) $this->serial('2026-03-20'), 'B3' => 'Expense', 'C3' => 'Rent', 'F3' => '400', 'G3' => 'No',
            'A4' => (string) $this->serial('2026-04-02'), 'B4' => 'Expense', 'C4' => 'Stock and materials', 'F4' => '230', 'G4' => 'Yes',
        ]);

        $this->assertEqualsWithDelta(150, (float) $this->shown($register, 'H2'), 0.0001);
        $this->assertEqualsWithDelta(1000, (float) $this->shown($register, 'I2'), 0.0001);
        $this->assertSame('', (string) $this->shown($register, 'H3'));
        $this->assertSame('400', $this->shown($register, 'I3'));
        $this->assertSame('3', $this->shown($register, 'J2'));
        $this->assertSame('2026', $this->shown($register, 'K2'));

        $summary = $this->tab($spreadsheet, 'Summary');
        $this->assertSame('2026', $this->shown($summary, 'B9'));
        $this->assertEqualsWithDelta(1000, (float) $this->shown($summary, 'C12'), 0.0001);
        $this->assertEqualsWithDelta(600, (float) $this->shown($summary, 'C13'), 0.0001);
        $this->assertEqualsWithDelta(400, (float) $this->shown($summary, 'C14'), 0.0001);
        $this->assertEqualsWithDelta(120, (float) $this->shown($summary, 'D15'), 0.0001);
        $this->assertEqualsWithDelta(1000, (float) $this->shown($summary, 'B21'), 0.0001, 'March income');
        $this->assertEqualsWithDelta(400, (float) $this->shown($summary, 'C21'), 0.0001, 'March expenses');
        $this->assertEqualsWithDelta(200, (float) $this->shown($summary, 'C22'), 0.0001, 'April expenses');
        $this->assertEqualsWithDelta(400, (float) $this->shown($summary, 'D31'), 0.0001);

        $this->fillIn($summary, ['B8' => '0']);
        $this->assertSame('0', $this->shown($register, 'H2'));
    }

    public function test_allowed_values_and_colour_rules_arrive_on_the_sheet(): void
    {
        $tab = $this->tab($this->make('expense-tracker'), 'Expenses');

        $layout = $tab->layout;
        $this->assertSame('list', $layout['validation_rules'][0]['type']);
        $this->assertStringContainsString('Rent', $layout['validation_rules'][0]['items']);
        $this->assertSame([1, 2, 200, 2], [$layout['validation_rules'][0]['row'], $layout['validation_rules'][0]['col'], $layout['validation_rules'][0]['row2'], $layout['validation_rules'][0]['col2']]);
        $this->assertSame('>', $layout['conditional_formatting_rules'][0]['operator']);
        $this->assertSame(1, $layout['frozen_rows']);
        $this->assertSame(240, $layout['col_widths'][1]);
        $this->assertTrue(Cell::where('sheet_tab_id', $tab->id)->where('row_index', 0)->where('col_index', 0)->value('formatting')['bold']);
    }

    public function test_a_typed_value_outside_a_template_s_choices_is_refused(): void
    {
        $tab = $this->tab($this->make('expense-tracker'), 'Expenses');
        $base = "/spreadsheets/{$tab->spreadsheet_id}/tabs/{$tab->id}";

        $answer = $this->postJson("{$base}/cells", ['version' => 0, 'edits' => [['row' => 1, 'col' => 2, 'value' => 'Not a category']]])->assertOk()->json();

        $this->assertNotEmpty($answer['refused']);
    }

    public function test_charts_come_with_the_template(): void
    {
        $spreadsheet = $this->make('expense-tracker');

        $this->assertSame('Expenses by category', ChartConfig::where('spreadsheet_id', $spreadsheet->id)->sole()->title);
    }

    public function test_the_page_lists_the_templates_by_group(): void
    {
        $this->get('/spreadsheets/create')->assertOk()
            ->assertSee('Equipment operating-hours report')->assertSee('Mining')->assertSee('expense-tracker')->assertSee(route('spreadsheets.from-template'));
    }

    public function test_starting_from_a_template_opens_it_named_after_it(): void
    {
        $response = $this->post(route('spreadsheets.from-template'), ['template' => 'stock-register']);

        $spreadsheet = Spreadsheet::where('name', 'Stock inventory register')->sole();
        $response->assertRedirect(route('spreadsheets.show', $spreadsheet));
        $this->assertSame($this->owner->id, $spreadsheet->owner_id);
        $this->assertNull($spreadsheet->team_id);
    }

    public function test_a_name_typed_first_is_used(): void
    {
        $this->post(route('spreadsheets.from-template'), ['template' => 'stock-register', 'name' => '  Yard stock ']);

        $this->assertSame(1, Spreadsheet::where('name', 'Yard stock')->count());
    }

    public function test_an_unknown_template_is_refused(): void
    {
        $this->postJson(route('spreadsheets.from-template'), ['template' => 'nothing'])->assertUnprocessable();
        $this->assertSame(0, Spreadsheet::count());
    }

    public function test_a_template_goes_to_a_team_the_person_may_add_to_and_no_other(): void
    {
        $team = $this->owner->currentTeam;
        $this->post(route('spreadsheets.from-template'), ['template' => 'stock-register', 'team_id' => $team->id]);
        $this->assertSame($team->id, Spreadsheet::sole()->team_id);

        $other = Team::factory()->create();
        $this->post(route('spreadsheets.from-template'), ['template' => 'stock-register', 'team_id' => $other->id])->assertNotFound();
        $this->assertSame(1, Spreadsheet::count());
    }

    public function test_a_team_member_who_can_only_read_cannot_add_a_template_to_the_team(): void
    {
        $team = $this->owner->currentTeam;
        $viewer = User::factory()->withPersonalTeam()->create();
        $team->users()->attach($viewer, ['role' => 'viewer']);
        $this->actingAs($viewer);

        $this->post(route('spreadsheets.from-template'), ['template' => 'stock-register', 'team_id' => $team->id])->assertForbidden();

        $this->assertSame(0, Spreadsheet::count());
    }
}
