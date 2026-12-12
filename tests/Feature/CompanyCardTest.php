<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\CompanyCard;
use App\Services\TemplateCatalogue;
use App\Services\WorkbookWriter;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * W3: a new workbook may be filled from the business's InfoDot profile with eight details only (the company card), and
 * only when the person saw them and kept the box ticked. Anything else stays a readable placeholder, and a detail is
 * always written as text. W4 (T1): only published blueprints are offered, with their jurisdiction and notice.
 */
class CompanyCardTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private User $user;

    private Team $acme;

    private Team $globex;

    /** @var array<string, array<string, mixed>> InfoDot's entry for each company, by uuid */
    private array $companies = [];

    private bool $unreachable = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'sheet', 'dotconnect.hub' => 'https://hub.test']);

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = $this->company('Acme (Pty) Ltd', self::ACME);
        $this->globex = $this->company('Globex', self::GLOBEX);

        $this->companies = [
            self::ACME => $this->entry(self::ACME, 'Acme (Pty) Ltd', ['trading_name' => 'Acme Trading', 'description' => 'We sell bolts.', 'location' => '1 Main Road, Durban',
                'contact_phone' => '0821234567', 'contact_email' => 'hello@acme.test', 'website' => 'https://acme.test', 'registration_number' => '2019/123456/07', 'vat_number' => '4123456789']),
            self::GLOBEX => $this->entry(self::GLOBEX, 'Globex', ['trading_name' => 'Globex Corporation', 'vat_number' => '4999999999']),
        ];

        $this->mock(PersonContext::class, function ($mock) {
            // What the sign-in follow-up reads on every page: the person and their companies, as InfoDot holds them.
            $mock->shouldReceive('for')->andReturnUsing(function (string $person) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON ? ['person' => ['status' => 'active'], 'companies' => array_values($this->companies), 'active_company_uuid' => null] : null;
            });
            $mock->shouldReceive('company')->andReturnUsing(function (string $person, string $company) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON ? ($this->companies[$company] ?? null) : null;
            });
        });

        $this->actingAs($this->user);
    }

    private function company(string $name, string $uuid): Team
    {
        $team = Team::factory()->create(['name' => $name, 'personal_team' => false, 'user_id' => $this->user->id]);
        $team->forceFill(['infodot_team_uuid' => $uuid])->save();
        $team->users()->attach($this->user, ['role' => 'admin']);

        return $team;
    }

    /**
     * @param  array<string, string>  $profile
     * @return array<string, mixed>
     */
    private function entry(string $uuid, string $name, array $profile): array
    {
        return ['uuid' => $uuid, 'name' => $name, 'role' => 'owner', 'access' => ['allowed' => true, 'reason' => null], 'profile' => [
            'trading_name' => null, 'business_type' => 'Private company', 'industry' => 'Hardware wholesale', 'registration_number' => null,
            'registration_country' => 'Botswana', 'vat_number' => null, 'billing_country' => 'Namibia', 'location' => null, 'website' => null,
            'contact_email' => null, 'contact_phone' => null, ...$profile,
        ]];
    }

    /** @param  array<string, mixed>  $extra */
    private function start(string $template, Team $team, bool $tick = true, ?array $seenCard = null, array $extra = []): Spreadsheet
    {
        $card = $seenCard ?? app(CompanyCard::class)->for($this->user, $team);
        $this->post(route('spreadsheets.from-template'), ['template' => $template, 'team_id' => $team->id,
            ...($tick ? ['fill_from_infodot' => '1'] : []),
            ...($card !== null ? ['seen' => [$team->id => CompanyCard::fingerprint($card)]] : []),
            ...$extra,
        ])->assertRedirect();

        return Spreadsheet::latest('id')->firstOrFail();
    }

    private function cell(Spreadsheet $spreadsheet, string $sheet, int $row, int $col): ?Cell
    {
        $tab = $spreadsheet->sheetTabs()->where('name', $sheet)->sole();
        $this->getJson("/spreadsheets/{$spreadsheet->id}/tabs/{$tab->id}/sheet")->assertOk();

        return Cell::where('sheet_tab_id', $tab->id)->where('row_index', $row)->where('col_index', $col)->first();
    }

    /** The details block on the procurement tracker's summary: registration, VAT, address, phone, email in B5:B9. */
    private function details(Spreadsheet $spreadsheet): array
    {
        return array_map(fn (int $row) => $this->cell($spreadsheet, 'Summary', $row, 1)?->raw_value, [4, 5, 6, 7, 8]);
    }

    public function test_the_card_holds_the_eight_allowed_details_and_nothing_else(): void
    {
        $card = app(CompanyCard::class)->for($this->user, $this->acme);

        $this->assertSame(array_keys(CompanyCard::FIELDS), array_keys($card));
        $this->assertSame(['company_name' => 'Acme Trading', 'company_description' => 'We sell bolts.', 'company_address' => '1 Main Road, Durban',
            'company_phone' => '0821234567', 'company_email' => 'hello@acme.test', 'company_website' => 'https://acme.test',
            'company_registration' => '2019/123456/07', 'company_vat' => '4123456789'], $card);

        foreach (['Private company', 'Hardware wholesale', 'Botswana', 'Namibia'] as $excluded) {
            $this->assertNotContains($excluded, $card);
        }
    }

    public function test_the_company_name_falls_back_to_the_company_s_own_name(): void
    {
        $this->companies[self::ACME]['profile']['trading_name'] = '  ';

        $this->assertSame('Acme (Pty) Ltd', app(CompanyCard::class)->for($this->user, $this->acme)['company_name']);
    }

    public function test_excluded_profile_fields_never_reach_the_page_or_a_workbook(): void
    {
        $page = $this->get('/spreadsheets/create')->assertOk();
        foreach (['Private company', 'Hardware wholesale', 'Botswana', 'Namibia'] as $excluded) {
            $page->assertDontSee($excluded);
        }

        $spreadsheet = $this->start('procurement-tracker', $this->acme);
        $values = Cell::where('spreadsheet_id', $spreadsheet->id)->pluck('raw_value')->implode('|');
        foreach (['Private company', 'Hardware wholesale', 'Botswana', 'Namibia'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $values);
        }
    }

    public function test_a_ticked_box_fills_the_template_from_the_card_it_showed(): void
    {
        $spreadsheet = $this->start('procurement-tracker', $this->acme);

        $this->assertSame('Acme Trading', $this->cell($spreadsheet, 'Summary', 0, 0)->raw_value);
        $this->assertSame(['2019/123456/07', '4123456789', '1 Main Road, Durban', '0821234567', 'hello@acme.test'], $this->details($spreadsheet));
        $phone = $this->cell($spreadsheet, 'Summary', 7, 1);
        $this->assertSame('text', $phone->formatting['number_format'], 'a phone number keeps its leading nought');
        $this->assertSame($this->acme->id, $spreadsheet->team_id);
    }

    public function test_an_unticked_box_leaves_readable_placeholders(): void
    {
        $spreadsheet = $this->start('procurement-tracker', $this->acme, tick: false);

        $this->assertSame('[Company name]', $this->cell($spreadsheet, 'Summary', 0, 0)->raw_value);
        $this->assertSame(['[Registration number]', '[VAT number]', '[Business address]', '[Phone number]', '[Email address]'], $this->details($spreadsheet));
    }

    public function test_a_detail_infodot_does_not_hold_becomes_a_placeholder_never_a_blank_or_a_guess(): void
    {
        $spreadsheet = $this->start('procurement-tracker', $this->globex);

        $this->assertSame('Globex Corporation', $this->cell($spreadsheet, 'Summary', 0, 0)->raw_value);
        $this->assertSame(['[Registration number]', '4999999999', '[Business address]', '[Phone number]', '[Email address]'], $this->details($spreadsheet));
    }

    public function test_profile_values_that_look_like_formulas_are_written_as_text(): void
    {
        $this->companies[self::ACME]['profile'] = [...$this->companies[self::ACME]['profile'],
            'trading_name' => '=HYPERLINK("http://evil.test","Click")', 'registration_number' => '+27 SUM(1,2)', 'vat_number' => '-2+3', 'location' => '@SUM(A1:A2)', 'contact_phone' => '=1+1'];

        $spreadsheet = $this->start('procurement-tracker', $this->acme);

        $name = $this->cell($spreadsheet, 'Summary', 0, 0);
        $this->assertNull($name->formula);
        $this->assertSame('=HYPERLINK("http://evil.test","Click")', $name->raw_value);
        $this->assertSame(['+27 SUM(1,2)', '-2+3', '@SUM(A1:A2)', '=1+1', 'hello@acme.test'], $this->details($spreadsheet));
        foreach ([4, 5, 6, 7] as $row) {
            $cell = $this->cell($spreadsheet, 'Summary', $row, 1);
            $this->assertNull($cell->formula);
            $this->assertNotSame('2', (string) $cell->computed_value);
            $this->assertNotSame('1', (string) $cell->computed_value);
        }
        $this->assertSame(0, Cell::where('spreadsheet_id', $spreadsheet->id)->where('formula', 'like', '%HYPERLINK%')->count());
    }

    public function test_profile_values_that_look_like_formulas_stay_text_when_the_workbook_leaves(): void
    {
        $this->companies[self::ACME]['profile'] = [...$this->companies[self::ACME]['profile'],
            'trading_name' => '=HYPERLINK("http://evil.test","Click")', 'registration_number' => '+27 SUM(1,2)', 'vat_number' => '-2+3', 'location' => '@SUM(A1:A2)'];
        $spreadsheet = $this->start('procurement-tracker', $this->acme);

        $path = app(WorkbookWriter::class)->write($spreadsheet->fresh(), 'xlsx');
        rename($path, "{$path}.xlsx");
        try {
            $summary = IOFactory::createReader('Xlsx')->load("{$path}.xlsx")->getSheetByName('Summary');
            foreach (['A1' => '=HYPERLINK("http://evil.test","Click")', 'B5' => '+27 SUM(1,2)', 'B6' => '-2+3', 'B7' => '@SUM(A1:A2)'] as $reference => $value) {
                $this->assertSame(DataType::TYPE_STRING, $summary->getCell($reference)->getDataType(), $reference);
                $this->assertSame($value, $summary->getCell($reference)->getValue());
            }
        } finally {
            @unlink("{$path}.xlsx");
        }

        $tab = $spreadsheet->sheetTabs()->where('name', 'Summary')->sole();
        $csv = (string) $this->get(route('spreadsheets.export.tsv', $spreadsheet).'?sheet_tab_id='.$tab->id)->assertOk()->getContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'@SUM(A1:A2)", $csv);
        $this->assertStringContainsString("'+27 SUM(1,2)", $csv);
    }

    public function test_nothing_is_filled_when_infodot_cannot_be_reached(): void
    {
        $this->unreachable = true;

        $this->get('/spreadsheets/create')->assertOk()->assertDontSee('Fill in my business details from InfoDot');
        $spreadsheet = $this->start('procurement-tracker', $this->acme, seenCard: ['company_name' => 'Acme Trading']);

        $this->assertSame('[Company name]', $this->cell($spreadsheet, 'Summary', 0, 0)->raw_value);
    }

    public function test_another_company_s_card_is_never_used(): void
    {
        $globex = app(CompanyCard::class)->for($this->user, $this->globex);

        // The fingerprint of Globex's card posted for Acme does not match Acme's card, so nothing is filled.
        $spreadsheet = $this->start('procurement-tracker', $this->acme, seenCard: $globex);
        $this->assertSame('[Company name]', $this->cell($spreadsheet, 'Summary', 0, 0)->raw_value);

        // A company InfoDot does not list for this person has no card, even though the team exists here.
        unset($this->companies[self::GLOBEX]);
        $this->assertNull(app(CompanyCard::class)->for($this->user, $this->globex));

        // An entry InfoDot answers for a different company is not taken for this one.
        $this->companies[self::GLOBEX] = [...$this->companies[self::ACME]];
        $this->assertNull(app(CompanyCard::class)->for($this->user, $this->globex));
    }

    public function test_a_card_that_changed_after_the_page_showed_it_is_not_used(): void
    {
        $shown = app(CompanyCard::class)->for($this->user, $this->acme);
        $this->companies[self::ACME]['profile']['trading_name'] = 'Acme Renamed';

        $spreadsheet = $this->start('procurement-tracker', $this->acme, seenCard: $shown);

        $this->assertSame('[Company name]', $this->cell($spreadsheet, 'Summary', 0, 0)->raw_value);
    }

    public function test_the_card_is_never_read_for_a_personal_workbook_or_a_business_the_person_is_not_in(): void
    {
        $this->assertNull(app(CompanyCard::class)->for($this->user, $this->user->personalTeam()));

        $stranger = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb']);
        $this->assertNull(app(CompanyCard::class)->for($stranger, $this->acme));

        config(['dotconnect.enabled' => false]);
        $this->assertNull(app(CompanyCard::class)->for($this->user, $this->acme));
    }

    public function test_the_page_shows_the_values_that_will_be_used_with_the_box_ticked(): void
    {
        $this->user->switchTeam($this->acme);

        $this->get('/spreadsheets/create')->assertOk()
            ->assertSee('Fill in my business details from InfoDot')
            ->assertSee('name="fill_from_infodot" value="1"', false)
            ->assertSee('checked', false)
            ->assertSee('Acme Trading')->assertSee('4123456789')->assertSee('Globex Corporation')
            ->assertSee('name="seen['.$this->acme->id.']" value="'.CompanyCard::fingerprint(app(CompanyCard::class)->for($this->user, $this->acme)).'"', false);
    }

    public function test_the_page_shows_each_template_s_jurisdiction_and_notice(): void
    {
        $this->get('/spreadsheets/create')->assertOk()
            ->assertSee('Employee register')->assertSee('A starting point, not legal advice.')
            ->assertSee('South Africa')->assertSee('Any country');
    }

    public function test_a_blueprint_that_is_not_published_is_neither_offered_nor_built(): void
    {
        $directory = storage_path('framework/testing/templates-'.uniqid());
        File::ensureDirectoryExists($directory);
        File::copy(resource_path('templates/risk-register.php'), "{$directory}/risk-register.php");
        File::put("{$directory}/draft-register.php", str_replace(["'risk-register'", "'Risk register'", "'published'"], ["'draft-register'", "'Draft register'", "'draft'"], File::get(resource_path('templates/risk-register.php'))));
        $this->app->instance(TemplateCatalogue::class, new TemplateCatalogue($directory));

        try {
            $catalogue = app(TemplateCatalogue::class);
            $this->assertArrayHasKey('draft-register', $catalogue->all());
            $this->assertSame(['risk-register'], array_keys($catalogue->published()));
            $this->assertNull($catalogue->find('draft-register'));

            $this->get('/spreadsheets/create?template=draft-register')->assertOk()->assertDontSee('Draft register')->assertSee('Risk register');
            $this->postJson(route('spreadsheets.from-template'), ['template' => 'draft-register'])->assertUnprocessable();
            $this->assertSame(0, Spreadsheet::count());
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
