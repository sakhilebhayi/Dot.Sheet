<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Sso\SheetProvisioner;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, the companies a person belongs to in Dot.Sheet follow InfoDot while they work, and
 * InfoDot's changes arrive as events. Leaving a company still goes through InfoDot's membership question
 * (RecheckCompanyMembership). With Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANIES = 'https://infodot.test/api/ecosystem/companies/';

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    /** @var array<string, array<string, string>|null|false> what the membership question answers, per company */
    private array $membership = [];

    private int $membershipAsked = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config(['ecosystem.infodot' => [
            'redeem_url' => 'https://infodot.test/api/ecosystem/redeem', 'platform' => 'sheet', 'secret' => Str::random(40),
            'timeout' => 2, 'provision' => true, 'entitlement_check' => true, 'companies_url' => null, 'entitlement_timeout' => 2,
        ]]);
        config(['ecosystem.infodot.switcher_cache_key' => 'test:switcher-answer']);
        Cache::put('test:switcher-answer', ['ok' => true, 'personal' => false, 'rows' => [
            ['key' => 'sheet', 'name' => 'Dot.Sheet', 'entitled' => true, 'plain' => false, 'status' => 'active'],
        ]], 3600);

        config([
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'sheet',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => 'sheet-test-secret',
        ]);

        $this->hub = (new FakeHub)->install();

        // InfoDot's older company read: what the company holds, and (when asked with member=) whether the person is in it.
        Http::fake([self::COMPANIES.'*' => function (Request $request) {
            preg_match('#/companies/([^/]+)/platforms#', $request->url(), $m);
            $company = rawurldecode($m[1] ?? '');
            $body = ['contract' => 2, 'platform' => 'sheet', 'company' => ['uuid' => $company, 'personal' => false], 'platforms' => [
                ['key' => 'sheet', 'name' => 'Dot.Sheet', 'status' => 'active', 'entitled' => true, 'is_core' => false, 'available' => true, 'access_mode' => 'everyone'],
            ]];

            if (str_contains($request->url(), 'member=')) {
                $this->membershipAsked++;
                $answer = array_key_exists($company, $this->membership) ? $this->membership[$company] : ['role' => 'editor'];
                if ($answer !== false) {
                    $body['member'] = $answer;
                }
            }

            return Http::response($body);
        }]);

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /** One company in InfoDot's answer about a person. */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /** What InfoDot says about the person from now on. */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active'): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1,
            'platform' => 'sheet',
            'person' => ['uuid' => self::PERSON, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    private function open(): TestResponse
    {
        return $this->actingAs($this->user->fresh())->get(route('dashboard'));
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor'): Team
    {
        $owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $team->users()->attach($this->user->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team): ?string
    {
        return $team->users()->where('users.id', $this->user->id)->first()?->membership->role;
    }

    private function deliver(string $type, ?string $company, ?string $person, array $data = []): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'sheet']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_with_connect_off_the_context_is_never_read_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->open()->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();

        $this->actingAs($local)->get(route('dashboard'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_sheet_is_not_created_and_keeps_its_members(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false), $this->company(self::GLOBEX, 'Globex', 'editor', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        $this->assertSame(0, $this->membershipAsked);
    }

    public function test_a_company_infodot_no_longer_lists_is_left_only_when_the_membership_question_confirms_it(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $workbook = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->user->id, 'team_id' => $acme->id, 'name' => 'Q4']);
        $this->membership[self::ACME] = null;      // InfoDot confirms: not a member
        $this->membership[self::GLOBEX] = false;   // InfoDot gives no clear answer
        $this->infodotSays([]);

        $this->open()->assertOk();

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($acme));
        $this->assertSame($acme->user_id, $workbook->fresh()->owner_id, 'the company keeps its workbook');
        $this->assertTrue($person->belongsToTeam($globex), 'an unclear answer changes nothing');
    }

    public function test_someone_removed_from_the_company_they_are_working_in_lands_in_their_own_workspace(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($acme);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();

        $this->membership[self::ACME] = null;
        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($acme));
        $this->assertTrue($person->currentTeam->personal_team);
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->role($team));
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->company('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: true, personal: true)]);

        $this->open()->assertOk()->assertSessionHas(EnsureCompanyEntitled::PERSONAL, true);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;

        $this->open()->assertOk();
        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_opens_in_the_business_they_are_working_in(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'editor')], self::GLOBEX);

        app(SheetProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;

        app(SheetProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk(); // the membership answer "still a member" is now remembered for a minute

        $this->membership[self::ACME] = null;
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
    }

    public function test_a_removal_event_infodot_does_not_confirm_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_role_change_event_is_followed_at_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->membership[self::ACME] = ['role' => 'viewer'];

        $this->deliver('member.role_changed', self::ACME, self::PERSON, ['role' => 'editor', 'infodot_role' => 'member'])->assertOk();

        $this->assertSame('viewer', $this->role($team));
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_is_accepted_and_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('member.removed', self::GLOBEX, self::PERSON)->assertOk();
        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->membership[self::ACME] = null;

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'sheet', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }
}
