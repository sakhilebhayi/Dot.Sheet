<?php

namespace Tests\Feature;

use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * R-81 Phase 3: "Open in Dot.Sheet" from Dot.Files. The link shows a page that asks first; only the button starts a
 * workbook, in the business the page named, from a file fetched in the person's own name. With Dot Connect off (the
 * default) the page does not exist.
 */
class OpenFromFilesTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const DOC = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private FakeHub $hub;

    private User $editor;

    private Team $acme;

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
        $this->actingAs($this->editor);
    }

    private function filesHas(string $name = 'figures.csv', string $content = "a,b\n1,2\n", ?int $size = null): void
    {
        $document = ['uuid' => self::DOC, 'kind' => 'file', 'name' => $name, 'size' => $size ?? strlen($content), 'version' => 3, 'updated_at' => '2026-12-01T08:00:00+00:00'];
        $this->files['GET /documents/'.self::DOC] = [$document + ['used_in' => []], 200, []];
        $this->files['GET /documents/'.self::DOC.'/content'] = [$content, 200, ['X-Dot-Document-Version' => '3', 'X-Dot-Document-Checksum' => hash('sha256', $content)]];
        $this->files['PUT /documents/'.self::DOC.'/links'] = [['platform' => 'sheet'], 201, []];
    }

    private function start(?string $company = self::ACME): TestResponse
    {
        return $this->from('/open/files/'.self::DOC)->post('/open/files/'.self::DOC, ['company' => $company]);
    }

    /** @return list<string> "METHOD path" of each request Dot.Files received */
    private function asked(): array
    {
        return array_map(fn (Request $r) => $r->method().' '.Str::after((string) parse_url($r->url(), PHP_URL_PATH), '/api/connect/v1'), $this->sent);
    }

    public function test_with_connect_off_the_page_does_not_exist(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->filesHas();

        $this->get('/open/files/'.self::DOC)->assertNotFound();
        $this->start()->assertNotFound();
        $this->assertSame([], $this->sent);
        $this->assertSame(0, Spreadsheet::count());
    }

    public function test_a_guest_is_sent_to_sign_in_and_a_bad_address_is_not_found(): void
    {
        $this->get('/open/files/not-a-uuid')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->get('/open/files/'.self::DOC)->assertRedirect();
        $this->assertSame([], $this->sent);
    }

    public function test_the_page_names_the_file_and_the_business_and_makes_nothing(): void
    {
        $this->filesHas();

        $this->get('/open/files/'.self::DOC)->assertOk()
            ->assertSee('figures.csv')->assertSee('Northwind') // the name InfoDot gives the company
            ->assertSee('Start the workbook')
            ->assertSee('The file in Dot.Files stays as it is');

        $this->assertSame(['GET /documents/'.self::DOC], $this->asked(), 'the content is not fetched to show the page');
        $this->assertSame(0, Spreadsheet::count());
    }

    public function test_the_button_starts_a_workbook_in_that_business_and_dot_files_is_told(): void
    {
        $this->filesHas();

        $response = $this->start();
        $sheet = Spreadsheet::sole();

        $response->assertRedirect(route('spreadsheets.show', $sheet));
        $this->assertSame($this->acme->id, $sheet->team_id);
        $this->assertSame($this->editor->id, $sheet->owner_id);
        $this->assertSame('figures', $sheet->name);
        $this->assertContains('PUT /documents/'.self::DOC.'/links', $this->asked());

        $ask = collect($this->hub->requests)->last(fn (Request $r) => str_ends_with($r->url(), '/token'))->data();
        $this->assertSame([self::PERSON, self::ACME], [$ask['subject'], $ask['company']]);
    }

    public function test_switching_business_after_the_page_opened_makes_nothing(): void
    {
        $this->filesHas();

        $this->start('22222222-2222-4222-8222-222222222222')->assertRedirect('/open/files/'.self::DOC)->assertSessionHas('error');
        $this->assertSame(0, Spreadsheet::count());
        $this->assertSame([], $this->sent);
    }

    public function test_a_file_dot_sheet_cannot_read_or_one_too_large_is_explained_with_no_button(): void
    {
        $this->filesHas('Lease.pdf');
        $this->get('/open/files/'.self::DOC)->assertOk()->assertSee('Dot.Sheet opens CSV and Excel files')->assertDontSee('Start the workbook');
        $this->start()->assertSessionHas('error');

        $this->filesHas('big.csv', 'a', 11 * 1024 * 1024);
        $this->get('/open/files/'.self::DOC)->assertOk()->assertSee('larger than 10 MB')->assertDontSee('Start the workbook');
        $this->assertSame(0, Spreadsheet::count());
    }

    public function test_a_file_that_is_not_the_persons_to_open_says_so(): void
    {
        $this->get('/open/files/'.self::DOC)->assertOk()->assertSee('no longer has that document')->assertDontSee('Start the workbook');
        $this->start()->assertSessionHas('error');

        $this->files['GET /documents/'.self::DOC] = [['error' => 'no_access'], 403, []];
        $this->get('/open/files/'.self::DOC)->assertOk()->assertSee('does not have you in this business yet');
        $this->assertSame(0, Spreadsheet::count());
    }

    public function test_a_personal_workspace_or_an_unlinked_business_is_told_what_to_do(): void
    {
        $this->filesHas();

        $this->acme->forceFill(['infodot_team_uuid' => null])->save();
        $this->get('/open/files/'.self::DOC)->assertOk()->assertSee('is not linked to its InfoDot company here yet')->assertDontSee('Start the workbook');

        $this->editor->switchTeam($this->editor->personalTeam());
        $this->actingAs($this->editor->fresh())->get('/open/files/'.self::DOC)->assertOk()->assertSee('belong to a business')->assertDontSee('Start the workbook');
        $this->start()->assertSessionHas('error');
        $this->assertSame([], $this->sent);
        $this->assertSame(0, Spreadsheet::count());
    }

    public function test_someone_who_may_only_read_in_the_business_cannot_start_a_workbook(): void
    {
        $this->filesHas();
        $this->hub->people[self::PERSON]['companies'][0]['role'] = 'viewer'; // InfoDot decides the role here

        $this->actingAs($this->editor->fresh())->get('/open/files/'.self::DOC)->assertOk()->assertSee('but not add new ones')->assertDontSee('Start the workbook');
        $this->start()->assertSessionHas('error');
        $this->assertSame(0, Spreadsheet::count());
    }
}
