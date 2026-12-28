<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\SpreadsheetVersion;
use App\Models\Team;
use App\Models\User;
use App\Services\CellWriter;
use App\Services\Integrations\FilesLibrary;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * R-81 Phase 2b: an editor imports a CSV or Excel file straight from the business's library in Dot.Files, asked for
 * in their own name. With Dot Connect off (the default) none of it exists.
 */
class FilesLibraryImportTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const DOC = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private FakeHub $hub;

    private User $editor;

    private Team $acme;

    private Spreadsheet $sheet;

    private SheetTab $tab;

    /** @var list<Request> what was sent to Dot.Files */
    private array $sent = [];

    /** @var array<string, array{0: mixed, 1: int, 2: array<string, string>}> answers by "METHOD path" */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'sheet',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => 'sheet-test-secret',
            'ecosystem.infodot.entitlement_check' => false,
        ]);

        $this->hub = (new FakeHub)->install();
        $this->hub->elsewhere = function (Request $request) {
            $this->sent[] = $request;
            $path = (string) Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/api/connect/v1');
            [$body, $status, $headers] = $this->files[$request->method().' '.$path] ?? [['error' => 'not_found'], 404, []];

            return Http::response($body, $status, $headers);
        };

        $this->editor = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->acme->users()->attach($this->editor->id, ['role' => 'editor']);
        $this->editor->switchTeam($this->acme);
        $this->hub->person(self::PERSON, self::ACME);

        $this->sheet = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->editor->id, 'team_id' => $this->acme->id, 'name' => 'Q4 forecast']);
        $this->tab = $this->sheet->sheetTabs()->firstOrFail();
        $this->actingAs($this->editor);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function filesHas(string $name = 'figures.csv', string $content = "a,b\n1,2\n", ?int $size = null): void
    {
        $document = ['uuid' => self::DOC, 'kind' => 'file', 'name' => $name, 'size' => $size ?? strlen($content), 'version' => 3, 'updated_at' => '2026-12-01T08:00:00+00:00'];
        $this->files['GET /documents'] = [['documents' => [$document, ['uuid' => (string) Str::uuid(), 'name' => 'Lease.pdf', 'size' => 10]], 'pointers' => [], 'next_before' => null], 200, []];
        $this->files['GET /documents/'.self::DOC] = [$document + ['used_in' => []], 200, []];
        $this->files['GET /documents/'.self::DOC.'/content'] = [$content, 200, ['X-Dot-Document-Version' => '3', 'X-Dot-Document-Checksum' => hash('sha256', $content)]];
        $this->files['PUT /documents/'.self::DOC.'/links'] = [['platform' => 'sheet'], 201, []];
    }

    private function import(?SheetTab $tab = null): TestResponse
    {
        return $this->postJson("/spreadsheets/{$this->sheet->id}/library/import", ['document' => self::DOC, 'sheet_tab_id' => ($tab ?? $this->tab)->id]);
    }

    private function value(int $row, int $col): ?string
    {
        return Cell::where('sheet_tab_id', $this->tab->id)->where('row_index', $row)->where('col_index', $col)->value('raw_value');
    }

    /** @return list<string> "METHOD path" of each request Dot.Files received */
    private function asked(): array
    {
        return array_map(fn (Request $r) => $r->method().' '.Str::after((string) parse_url($r->url(), PHP_URL_PATH), '/api/connect/v1'), $this->sent);
    }

    // ---- where it is offered ---------------------------------------------------------------------

    public function test_with_connect_off_nothing_is_offered_and_nothing_is_asked(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->filesHas();

        $this->get("/spreadsheets/{$this->sheet->id}")->assertOk()->assertDontSee('id="library"', false);
        $this->getJson("/spreadsheets/{$this->sheet->id}/library")->assertNotFound();
        $this->import()->assertNotFound();
        $this->assertSame([], $this->sent);
    }

    public function test_it_is_offered_in_a_business_infodot_knows_and_not_in_a_personal_workspace(): void
    {
        $this->get("/spreadsheets/{$this->sheet->id}")->assertOk()->assertSee('id="library"', false)->assertSee('From Dot.Files');

        $own = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->editor->id, 'team_id' => $this->editor->personalTeam()->id, 'name' => 'Mine']);
        $this->editor->switchTeam($this->editor->personalTeam());
        $this->actingAs($this->editor->fresh())->get("/spreadsheets/{$own->id}")->assertOk()->assertDontSee('id="library"', false);
        $this->getJson("/spreadsheets/{$own->id}/library")->assertNotFound();
    }

    public function test_someone_who_can_only_view_the_workbook_is_not_offered_it(): void
    {
        $viewer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $this->sheet->sharedUsers()->attach($viewer->id, ['permission' => 'view']);

        $this->actingAs($viewer)->getJson("/spreadsheets/{$this->sheet->id}/library")->assertForbidden();
        $this->actingAs($viewer)->postJson("/spreadsheets/{$this->sheet->id}/library/import", ['document' => self::DOC])->assertForbidden();
        $this->assertSame([], $this->sent);
    }

    // ---- the list --------------------------------------------------------------------------------

    public function test_the_list_shows_what_an_import_can_read_asked_in_the_persons_name(): void
    {
        $this->filesHas();

        $this->getJson("/spreadsheets/{$this->sheet->id}/library?search=fig")->assertOk()
            ->assertExactJson(['documents' => [['uuid' => self::DOC, 'name' => 'figures.csv', 'size' => 8, 'updated_at' => '2026-12-01T08:00:00+00:00']], 'next_before' => null]);

        $ask = collect($this->hub->requests)->last(fn (Request $r) => str_ends_with($r->url(), '/token'))->data();
        $this->assertSame(['files', 'documents.read', self::PERSON, self::ACME], [$ask['audience'], $ask['scope'], $ask['subject'], $ask['company']]);
        $this->assertStringContainsString('search=fig', $this->sent[0]->url());
    }

    public function test_a_refusal_or_an_outage_comes_back_as_words(): void
    {
        $this->files['GET /documents'] = [['error' => 'no_access'], 403, []];
        $this->getJson("/spreadsheets/{$this->sheet->id}/library")->assertStatus(422)->assertJsonPath('message', 'Dot.Files does not have you in this business yet. Open Dot.Files once, then try again.');

        $this->files['GET /documents'] = [['error' => 'access_unconfirmed'], 503, []];
        $this->getJson("/spreadsheets/{$this->sheet->id}/library")->assertStatus(503)->assertJsonPath('message', 'Dot.Files cannot be reached right now. Try again in a moment.');
    }

    // ---- the import ------------------------------------------------------------------------------

    public function test_a_file_from_the_library_lands_on_the_sheet_and_dot_files_is_told_it_is_used(): void
    {
        $this->filesHas();

        $this->import()->assertOk()->assertJsonPath('success', true)->assertJsonPath('name', 'figures.csv')->assertJsonPath('copied', false);

        $this->assertSame(['a', 'b', '1', '2'], [$this->value(0, 0), $this->value(0, 1), $this->value(1, 0), $this->value(1, 1)]);
        $this->assertSame(['GET /documents/'.self::DOC, 'GET /documents/'.self::DOC.'/content', 'PUT /documents/'.self::DOC.'/links'], $this->asked());

        $link = $this->sent[2]->data();
        $this->assertSame(['workbook', (string) $this->sheet->uuid, 'Q4 forecast', 'imported_into'], [$link['record_type'], $link['record_uuid'], $link['label'], $link['relation']]);
    }

    public function test_the_sheet_as_it_was_is_copied_first_like_any_import(): void
    {
        app(CellWriter::class)->write($this->sheet->id, $this->tab->id, [['row' => 5, 'col' => 5, 'value' => 'kept']], $this->editor->id);
        $this->filesHas();

        $this->import()->assertOk()->assertJsonPath('copied', true);

        $this->assertSame(1, SpreadsheetVersion::where('spreadsheet_id', $this->sheet->id)->count());
    }

    public function test_a_file_an_import_cannot_read_is_refused_before_its_content_is_fetched(): void
    {
        $this->filesHas('Lease.pdf');
        $this->import()->assertStatus(422)->assertJsonPath('message', 'Import a CSV or Excel file.');

        $this->filesHas('huge.csv', 'x', 11 * 1024 * 1024);
        $this->import()->assertStatus(422)->assertJsonPath('message', 'That file is larger than 10 MB.');

        $this->assertNotContains('GET /documents/'.self::DOC.'/content', $this->asked());
        $this->assertNull($this->value(0, 0));
    }

    public function test_a_document_that_is_gone_or_not_theirs_changes_nothing(): void
    {
        $this->import()->assertStatus(422)->assertJsonPath('message', 'Dot.Files no longer has that document, or it is not yours to open.');
        $this->postJson("/spreadsheets/{$this->sheet->id}/library/import", ['document' => 'not-a-uuid'])->assertStatus(422);

        $this->assertNull($this->value(0, 0));
    }

    public function test_not_being_able_to_note_the_use_does_not_undo_the_import(): void
    {
        $this->filesHas();
        $this->files['PUT /documents/'.self::DOC.'/links'] = [['error' => 'no_access'], 403, []];

        $this->import()->assertOk()->assertJsonPath('success', true);
        $this->assertSame('a', $this->value(0, 0));
    }

    public function test_nothing_is_left_in_the_temporary_folder(): void
    {
        $this->filesHas();
        $before = glob(sys_get_temp_dir().'/dotfiles-import-*') ?: [];

        $this->import()->assertOk();

        $this->assertSame($before, glob(sys_get_temp_dir().'/dotfiles-import-*') ?: []);
    }

    // ---- the workbook's own entry in the library --------------------------------------------------

    public function test_opening_a_business_workbook_lists_it_in_the_library_once(): void
    {
        $this->files['PUT /documents/pointers'] = [['kind' => 'pointer'], 201, []];

        $this->get("/spreadsheets/{$this->sheet->id}")->assertOk();

        $this->assertSame(['PUT /documents/pointers'], $this->asked());
        $this->assertFalse(app(FilesLibrary::class)->listSoon($this->sheet, $this->editor), 'not again today while the name is the same');
        $this->sheet->update(['name' => 'Q4 forecast (final)']);
        $this->assertTrue(app(FilesLibrary::class)->listSoon($this->sheet, $this->editor), 'a new name is listed again');
        $this->assertSame(['type' => 'workbook', 'uuid' => (string) $this->sheet->uuid, 'title' => 'Q4 forecast', 'path' => '/spreadsheets/'.$this->sheet->id], $this->sent[0]->data());
    }

    public function test_dot_files_being_away_never_stops_a_workbook_opening_or_being_deleted(): void
    {
        $this->hub->elsewhere = fn () => Http::response('', 502);

        $this->get("/spreadsheets/{$this->sheet->id}")->assertOk();
        $this->delete("/spreadsheets/{$this->sheet->id}")->assertRedirect();
        $this->assertNull(Spreadsheet::find($this->sheet->id));
    }

    public function test_deleting_the_workbook_takes_its_entry_off_the_list(): void
    {
        $this->files['DELETE /documents/pointers'] = [['removed' => 1], 200, []];

        $this->delete("/spreadsheets/{$this->sheet->id}")->assertRedirect();

        $this->assertSame(['DELETE /documents/pointers'], $this->asked());
        $this->assertSame(['type' => 'workbook', 'uuid' => (string) $this->sheet->uuid], $this->sent[0]->data());
    }
}
