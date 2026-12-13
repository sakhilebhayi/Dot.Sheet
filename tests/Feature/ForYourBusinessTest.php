<?php

namespace Tests\Feature;

use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\CompanyJourney;
use App\Services\TemplateCatalogue;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Connected template library, owner decision 13 December 2026: InfoDot sends the company's journey stage, and the new
 * workbook page shows a few published templates for that stage first, with the reason. Only for the company the page
 * starts in, and only when InfoDot gives that company's profile to Sheet.
 */
class ForYourBusinessTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private User $user;

    private Team $acme;

    /** @var array<string, mixed>|null */
    private ?array $journey = ['stage' => 'manage', 'stage_name' => 'Manage', 'level' => 3, 'level_name' => 'Running the business'];

    private bool $allowed = true;

    private bool $unreachable = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'sheet', 'dotconnect.hub' => 'https://hub.test']);

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = Team::factory()->create(['name' => 'Acme (Pty) Ltd', 'personal_team' => false, 'user_id' => $this->user->id]);
        $this->acme->forceFill(['infodot_team_uuid' => self::ACME])->save();
        $this->acme->users()->attach($this->user, ['role' => 'admin']);
        $this->user->forceFill(['current_team_id' => $this->acme->id])->save();

        $this->mock(PersonContext::class, function ($mock) {
            $entry = fn () => ['uuid' => self::ACME, 'name' => 'Acme (Pty) Ltd', 'role' => 'owner',
                'access' => ['allowed' => $this->allowed, 'reason' => $this->allowed ? null : 'not_activated'],
                ...($this->allowed ? ['profile' => ['trading_name' => 'Acme Trading', ...($this->journey === null ? [] : ['journey' => $this->journey])]] : [])];
            $mock->shouldReceive('for')->andReturnUsing(function (string $person) use ($entry) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON ? ['person' => ['status' => 'active'], 'companies' => [$entry()], 'active_company_uuid' => self::ACME] : null;
            });
            $mock->shouldReceive('company')->andReturnUsing(function (string $person, string $company) use ($entry) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON && $company === self::ACME ? $entry() : null;
            });
        });

        $this->actingAs($this->user);
    }

    /** @return list<string> */
    private function titlesFor(string $stage): array
    {
        return array_column(app(TemplateCatalogue::class)->forStage($stage), 'title');
    }

    public function test_the_page_shows_the_templates_for_the_companys_stage_with_the_reason(): void
    {
        $titles = $this->titlesFor('manage');
        $this->assertCount(3, $titles);

        $this->get(route('spreadsheets.create'))->assertOk()
            ->assertSee('For your business')
            ->assertSee('Acme (Pty) Ltd is in the Manage stage on InfoDot, level 3: Running the business.', false)
            ->assertSee('These templates are made for running the business well every day.')
            ->assertSeeInOrder(['For your business', ...$titles, 'Start from an idea'], false);
    }

    public function test_each_stage_brings_its_own_published_templates_those_for_that_stage_alone_first(): void
    {
        $catalogue = app(TemplateCatalogue::class);

        foreach (['start', 'manage', 'grow'] as $stage) {
            $found = $catalogue->forStage($stage);
            $this->assertNotEmpty($found, $stage);
            foreach ($found as $template) {
                $this->assertContains($stage, $template['standard']['stages']);
                $this->assertNotNull($catalogue->find($template['key']), 'only published blueprints');
            }
            $counts = array_map(fn (array $t) => count($t['standard']['stages']), $found);
            $sorted = $counts;
            sort($sorted);
            $this->assertSame($sorted, $counts);
        }

        $this->assertNotSame($this->titlesFor('start'), $this->titlesFor('grow'));
    }

    public function test_no_row_without_a_stage_or_with_an_unknown_one(): void
    {
        $this->journey = null;
        $this->get(route('spreadsheets.create'))->assertOk()->assertDontSee('For your business');

        $this->journey = ['stage' => 'elsewhere', 'level' => 9];
        $this->get(route('spreadsheets.create'))->assertOk()->assertDontSee('For your business');
    }

    public function test_no_row_for_a_company_infodot_does_not_give_to_sheet_or_when_it_cannot_be_reached(): void
    {
        $this->allowed = false;
        $this->assertNull(app(CompanyJourney::class)->for($this->user, $this->acme));
        $this->get(route('spreadsheets.create'))->assertOk()->assertDontSee('For your business');

        $this->allowed = true;
        $this->unreachable = true;
        $this->assertNull(app(CompanyJourney::class)->for($this->user, $this->acme));
        $this->get(route('spreadsheets.create'))->assertOk()->assertDontSee('For your business');
    }

    public function test_no_row_in_your_own_space_or_with_connect_off(): void
    {
        $this->user->forceFill(['current_team_id' => $this->user->personalTeam()->id])->save();
        $this->get(route('spreadsheets.create'))->assertOk()->assertDontSee('For your business');

        $this->user->forceFill(['current_team_id' => $this->acme->id])->save();
        config(['dotconnect.enabled' => false]);
        $this->assertNull(app(CompanyJourney::class)->for($this->user, $this->acme));
        $this->get(route('spreadsheets.create'))->assertOk()->assertDontSee('For your business');
    }
}
