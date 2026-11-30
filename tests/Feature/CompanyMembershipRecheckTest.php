<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\RecheckCompanyMembership;
use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Sso\SheetProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R-1: someone removed from a company in InfoDot leaves its team here on their next central sign-in, or within about a
 * minute of their next request in that company. An InfoDot that does not answer the membership question changes nothing.
 */
class CompanyMembershipRecheckTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANIES = 'https://infodot.test/api/ecosystem/companies/';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private User $owner;

    private User $member;

    private Team $acme;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ecosystem.infodot' => [
            'redeem_url' => 'https://infodot.test/api/ecosystem/redeem', 'platform' => 'sheet', 'secret' => Str::random(40),
            'timeout' => 2, 'provision' => true, 'entitlement_check' => true, 'companies_url' => null, 'entitlement_timeout' => 2,
        ]]);
        config(['ecosystem.infodot.switcher_cache_key' => 'test:switcher-answer']);
        Cache::put('test:switcher-answer', ['ok' => true, 'personal' => false, 'rows' => [
            ['key' => 'sheet', 'name' => 'Dot.Sheet', 'entitled' => true, 'plain' => false, 'status' => 'active'],
        ]], 3600);

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $this->acme = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->member = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $this->acme->users()->attach($this->member, ['role' => 'editor']);
        $this->member->switchTeam($this->acme);
    }

    /** InfoDot's answer for Acme; $member: an array (still a member, with that role), null (not a member), or absent. */
    private function infodot(array|null|false $member): void
    {
        Http::swap(new Factory);
        Http::fake([self::COMPANIES.self::ACME.'/platforms*' => function (Request $request) use ($member) {
            $body = ['contract' => 2, 'platform' => 'sheet', 'company' => ['uuid' => self::ACME, 'personal' => false], 'platforms' => [
                ['key' => 'sheet', 'name' => 'Dot.Sheet', 'status' => 'active', 'entitled' => true, 'is_core' => false, 'available' => true, 'access_mode' => 'everyone'],
            ]];
            if ($member !== false && str_contains($request->url(), 'member=')) {
                $body['member'] = $member;
            }

            return Http::response($body);
        }]);
    }

    public function test_a_person_removed_in_infodot_leaves_the_company_team_at_central_sign_in(): void
    {
        $workbook = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->member->id, 'team_id' => $this->acme->id, 'name' => 'Q4']);
        $this->infodot(null);

        app(SheetProvisioner::class)->afterSignIn($this->member, ['sub' => $this->member->infodot_user_uuid]);

        $this->assertFalse($this->member->fresh()->belongsToTeam($this->acme));
        $this->assertTrue($this->member->fresh()->currentTeam->personal_team, 'they carry on in their own workspace');
        $this->assertSame($this->owner->id, $workbook->fresh()->owner_id, 'the company keeps its workbook');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'member='.$this->member->infodot_user_uuid));
    }

    public function test_a_person_removed_in_infodot_is_turned_away_from_the_company_on_their_next_request(): void
    {
        $this->infodot(null);

        $this->actingAs($this->member)->get('/dashboard')
            ->assertRedirect(route('dashboard'))->assertSessionHas('error', fn ($m) => str_contains($m, 'no longer a member'));

        $this->assertFalse($this->member->fresh()->belongsToTeam($this->acme));
        $this->actingAs($this->member->fresh())->get('/dashboard')->assertOk();
    }

    public function test_a_json_request_gets_a_403_when_the_person_was_just_removed(): void
    {
        $this->infodot(null);

        $this->actingAs($this->member)->getJson('/search?q=x')->assertForbidden()->assertJsonPath('reason', 'not_a_member');
    }

    public function test_a_member_keeps_access_and_their_role_follows_infodot(): void
    {
        $this->infodot(['role' => 'viewer']);

        $this->actingAs($this->member)->get('/dashboard')->assertOk();

        $this->assertTrue($this->member->fresh()->belongsToTeam($this->acme));
        $this->assertSame('viewer', $this->acme->users()->where('users.id', $this->member->id)->first()->membership->role);
    }

    public function test_an_infodot_that_does_not_answer_the_question_changes_nothing(): void
    {
        $this->infodot(false);

        $this->actingAs($this->member)->get('/dashboard')->assertOk();
        app(SheetProvisioner::class)->afterSignIn($this->member, ['sub' => $this->member->infodot_user_uuid]);

        $this->assertTrue($this->member->fresh()->belongsToTeam($this->acme));
        $this->assertSame('editor', $this->acme->users()->where('users.id', $this->member->id)->first()->membership->role);
    }

    public function test_infodot_being_down_changes_nothing(): void
    {
        Http::swap(new Factory);
        Http::fake([self::COMPANIES.'*' => Http::response('', 502)]);

        $this->assertSame([], app(RecheckCompanyMembership::class)($this->member));
        $this->assertTrue($this->member->fresh()->belongsToTeam($this->acme));
    }

    /** InfoDot answers per person: $roles maps a person's InfoDot uuid to their role, or null when not a member. */
    private function infodotPerPerson(array $roles): void
    {
        Http::swap(new Factory);
        Http::fake([self::COMPANIES.self::ACME.'/platforms*' => function (Request $request) use ($roles) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $role = $roles[$query['member'] ?? ''] ?? null;

            return Http::response(['contract' => 2, 'platform' => 'sheet', 'company' => ['uuid' => self::ACME, 'personal' => false], 'platforms' => [
                ['key' => 'sheet', 'name' => 'Dot.Sheet', 'status' => 'active', 'entitled' => true, 'is_core' => false, 'available' => true, 'access_mode' => 'everyone'],
            ], 'member' => $role === null ? null : ['role' => $role]]);
        }]);
    }

    public function test_a_local_owner_who_left_hands_the_team_to_a_member_infodot_confirms_as_admin(): void
    {
        $admin = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => (string) Str::uuid()]);
        $this->acme->users()->attach($admin, ['role' => 'admin']);
        $workbook = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->owner->id, 'team_id' => $this->acme->id, 'name' => 'Ledger']);
        $this->owner->switchTeam($this->acme);
        $this->infodotPerPerson([$admin->infodot_user_uuid => 'admin', $this->member->infodot_user_uuid => 'editor']);

        $removed = app(RecheckCompanyMembership::class)($this->owner);

        $this->assertSame([$this->acme->id], $removed);
        $acme = $this->acme->fresh();
        $this->assertSame($admin->id, $acme->user_id, 'the confirmed admin owns the team now');
        $this->assertFalse($acme->users()->where('users.id', $admin->id)->exists(), 'an owner needs no membership row');
        $this->assertFalse($this->owner->fresh()->belongsToTeam($acme));
        $this->assertSame($admin->id, $workbook->fresh()->owner_id, "the company keeps the leaver's workbook");
        $this->assertTrue($this->owner->fresh()->currentTeam->personal_team);
        $this->assertTrue($this->member->fresh()->belongsToTeam($acme), 'everyone else stays');
    }

    public function test_a_member_infodot_lists_only_as_editor_is_not_made_owner(): void
    {
        $this->infodotPerPerson([$this->member->infodot_user_uuid => 'editor']);

        $this->assertSame([], app(RecheckCompanyMembership::class)($this->owner));
        $this->assertSame($this->owner->id, $this->acme->fresh()->user_id, 'with no one confirmed as owner or admin, nothing changes');
        $this->assertTrue($this->owner->fresh()->belongsToTeam($this->acme));
    }

    public function test_infodot_being_unclear_about_the_candidates_changes_nothing_for_the_owner(): void
    {
        Http::swap(new Factory);
        Http::fake([self::COMPANIES.self::ACME.'/platforms*' => function (Request $request) {
            // The owner is answered "not a member"; everyone else gets no clear answer.
            return str_contains($request->url(), 'member='.$this->owner->infodot_user_uuid)
                ? Http::response(['company' => ['uuid' => self::ACME], 'platforms' => [], 'member' => null])
                : Http::response('', 503);
        }]);

        $this->assertSame([], app(RecheckCompanyMembership::class)($this->owner));
        $this->assertSame($this->owner->id, $this->acme->fresh()->user_id);
    }

    public function test_the_answer_is_asked_at_most_once_a_minute(): void
    {
        $this->infodot(['role' => 'editor']);

        foreach (range(1, 3) as $_) {
            $this->actingAs($this->member)->get('/dashboard')->assertOk();
        }

        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'member='))->count());
    }
}
