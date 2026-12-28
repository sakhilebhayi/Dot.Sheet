<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Services\CellWriter;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * R-81 Phase 2c: another Dot platform lists a business's workbooks and reads one sheet for the person working in it.
 * They reach what that person could open here and nothing else, and reading changes nothing.
 */
class ConnectWorkbooksTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private const BASE = '/api/connect/v1/workbooks';

    private FakeHub $hub;

    private User $user;

    private Team $acme;

    private Spreadsheet $workbook;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'sheet', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => 'sheet-test-secret']);

        $this->hub = (new FakeHub)->install();
        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = $this->company(self::ACME, 'Acme');
        $this->acme->users()->attach($this->user->id, ['role' => 'editor']);
        $this->workbook = $this->workbookIn($this->acme, 'Bank statement November', [
            ['Date', 'Description', 'Amount'], ['2026-11-03', 'Rent', '-4000'], ['2026-11-05', 'Sales', '=1000+250'],
        ]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function company(string $uuid, string $name): Team
    {
        return Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
    }

    /** @param  list<list<string>>  $rows */
    private function workbookIn(Team $team, string $name, array $rows = [], ?User $owner = null): Spreadsheet
    {
        $workbook = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => ($owner ?? $team->owner)->id, 'team_id' => $team->id, 'name' => $name]);
        $changes = [];
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                $changes[] = ['row' => $r, 'col' => $c, 'value' => $value];
            }
        }
        if ($changes !== []) {
            app(CellWriter::class)->write($workbook->id, $workbook->sheetTabs()->firstOrFail()->id, $changes, $workbook->owner_id);
        }

        return $workbook;
    }

    private function pass(string $scope = 'documents.read', string $caller = 'finance', ?string $company = self::ACME, ?string $person = self::PERSON): string
    {
        return $this->hub->pass(['aud' => 'sheet', 'azp' => $caller, 'use' => 'on_behalf', 'sub' => $person, 'company' => $company, 'role' => 'editor', 'infodot_role' => 'member', 'scope' => $scope]);
    }

    private function ask(string $path, ?string $pass = null): TestResponse
    {
        return $this->flushHeaders()->withToken($pass ?? $this->pass())->get(self::BASE.$path, ['Accept' => 'application/json']);
    }

    private function csvPath(?Spreadsheet $workbook = null): string
    {
        $workbook ??= $this->workbook;

        return '/'.$workbook->uuid.'/sheets/'.$workbook->sheetTabs()->firstOrFail()->id.'/csv';
    }

    // ---- who may come in ---------------------------------------------------------------------------

    public function test_with_connect_off_the_routes_do_not_exist(): void
    {
        config(['dotconnect.enabled' => false]);

        $this->ask('/')->assertNotFound();
        $this->ask($this->csvPath())->assertNotFound();
    }

    public function test_a_pass_must_be_for_a_person_and_carry_the_reading_scope(): void
    {
        $this->flushHeaders()->getJson(self::BASE)->assertUnauthorized();
        $this->ask('/', $this->hub->pass(['aud' => 'sheet', 'azp' => 'finance', 'scope' => 'documents.read']))->assertForbidden()->assertJsonPath('error', 'insufficient_scope');
        $this->ask('/', $this->pass('summary.read'))->assertForbidden()->assertJsonPath('error', 'insufficient_scope');
    }

    public function test_someone_not_in_the_business_here_gets_nothing(): void
    {
        $this->company(self::GLOBEX, 'Globex');

        $this->ask('/', $this->pass(company: self::GLOBEX))->assertForbidden()->assertJsonPath('error', 'no_access');
        $this->ask('/', $this->pass(person: (string) Str::uuid()))->assertForbidden();
        $this->ask('/', $this->pass(company: (string) Str::uuid()))->assertForbidden();
    }

    // ---- the list --------------------------------------------------------------------------------

    public function test_the_list_is_the_business_workbooks_the_person_can_reach(): void
    {
        $this->workbookIn($this->company(self::GLOBEX, 'Globex'), 'Rival budget');
        Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->user->id, 'team_id' => $this->user->personalTeam()->id, 'name' => 'My own notes']);
        $this->workbook->sheetTabs()->create(['name' => 'Hidden working', 'sort_order' => 1, 'hidden' => true]);

        $response = $this->ask('/')->assertOk()->assertJsonPath('company_uuid', self::ACME)->assertJsonCount(1, 'workbooks');

        $response->assertJsonPath('workbooks.0.uuid', (string) $this->workbook->uuid)->assertJsonPath('workbooks.0.name', 'Bank statement November')
            ->assertJsonCount(1, 'workbooks.0.sheets')->assertJsonPath('workbooks.0.sheets.0.name', 'Sheet1');
    }

    public function test_the_list_can_be_searched(): void
    {
        $this->workbookIn($this->acme, 'Budget 2027');

        $this->ask('/?search=budget')->assertOk()->assertJsonCount(1, 'workbooks')->assertJsonPath('workbooks.0.name', 'Budget 2027');
        $this->ask('/?search='.urlencode('100%'))->assertOk()->assertJsonCount(0, 'workbooks');
    }

    // ---- one sheet -------------------------------------------------------------------------------

    public function test_a_sheet_is_read_as_it_shows_with_a_checksum_of_what_was_read(): void
    {
        $before = Cell::count();
        $changed = $this->workbook->fresh()->updated_at;

        $response = $this->ask($this->csvPath())->assertOk();
        $csv = $response->getContent();

        $this->assertSame("Date,Description,Amount\n2026-11-03,Rent,-4000\n2026-11-05,Sales,1250\n", $csv);
        $response->assertHeader('X-Dot-Document-Checksum', hash('sha256', $csv))->assertHeader('X-Dot-Document-Name', rawurlencode('Bank statement November'))->assertHeader('X-Dot-Sheet-Name', 'Sheet1');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame([$before, (string) $changed], [Cell::count(), (string) $this->workbook->fresh()->updated_at], 'reading changes nothing');
    }

    public function test_another_business_workbook_a_made_up_one_and_a_sheet_of_another_workbook_all_look_the_same(): void
    {
        $theirs = $this->workbookIn($this->company(self::GLOBEX, 'Globex'), 'Rival budget', [['secret']]);
        $other = $this->workbookIn($this->acme, 'Budget 2027', [['x']]);

        $this->ask($this->csvPath($theirs))->assertNotFound()->assertExactJson(['error' => 'not_found']);
        $this->ask('/'.Str::uuid().'/sheets/1/csv')->assertNotFound()->assertExactJson(['error' => 'not_found']);
        $this->ask('/'.$this->workbook->uuid.'/sheets/'.$other->sheetTabs()->firstOrFail()->id.'/csv')->assertNotFound();
    }

    // ---- the routes every platform shares ----------------------------------------------------------

    public function test_summary_gives_counts_only(): void
    {
        $service = $this->hub->pass(['aud' => 'sheet', 'azp' => 'analytics', 'scope' => 'summary.read']);

        $response = $this->flushHeaders()->withToken($service)->getJson('/api/connect/v1/summary?company='.self::ACME)->assertOk()->assertJsonPath('summary.workbooks', 1);
        $this->assertStringNotContainsString('Bank statement', $response->getContent());
        $this->flushHeaders()->withToken($service)->getJson('/api/connect/v1/summary?company='.Str::uuid())->assertNotFound();
    }

    public function test_a_referenced_workbook_opens_for_the_person_who_can_reach_it(): void
    {
        $theirs = $this->workbookIn($this->company(self::GLOBEX, 'Globex'), 'Rival budget');

        $this->flushHeaders()->withToken($this->pass())->getJson('/api/connect/v1/open?type=workbook&uuid='.$this->workbook->uuid)->assertOk()
            ->assertExactJson(['url' => route('spreadsheets.show', $this->workbook), 'label' => 'Bank statement November']);
        $this->flushHeaders()->withToken($this->pass())->getJson('/api/connect/v1/open?type=workbook&uuid='.$theirs->uuid)->assertNotFound();
        $this->flushHeaders()->withToken($this->pass())->getJson('/api/connect/v1/open?type=invoice&uuid='.$this->workbook->uuid)->assertNotFound();
    }
}
