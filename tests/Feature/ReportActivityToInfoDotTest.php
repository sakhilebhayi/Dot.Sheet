<?php

namespace Tests\Feature;

use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Services\WorkbookApprovals;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of its workbooks waiting for approval, for the workbook's
 * owner (never the person who asked), with its card figures.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '44444444-4444-4444-8444-444444444444';

    private const OWNER = '33333333-3333-4333-8333-333333333333';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    private User $owner;

    private User $editor;

    private Team $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'sheet', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $this->acme = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        $this->editor = User::factory()->withPersonalTeam()->create();

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    private function workbook(string $name, ?Team $team = null): Spreadsheet
    {
        $sheet = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->owner->id, 'name' => $name, 'team_id' => ($team ?? $this->acme)->id]);
        $sheet->sharedUsers()->attach($this->editor->id, ['permission' => 'admin']);

        return $sheet;
    }

    public function test_workbooks_waiting_for_approval_go_to_their_owner_unless_the_owner_asked(): void
    {
        $approvals = app(WorkbookApprovals::class);
        Carbon::setTestNow('2026-12-07 09:00');
        $budget = $this->workbook('Budget 2027');
        $approvals->request($budget, $this->editor, 'Please check the totals');
        $forecast = $this->workbook('Forecast');
        $approvals->request($forecast, $this->owner, null);
        $decided = $this->workbook('Price list');
        $approvals->request($decided, $this->editor, null);
        $approvals->decide($decided, $this->owner, true, null);
        $this->workbook('Notes');

        $rival = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Rival', 'personal_team' => false]);
        $approvals->request($this->workbook('Theirs', $rival), $this->editor, null);

        Carbon::setTestNow('2026-12-08 10:00');
        $this->artisan('sheet:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports, 'Only the linked company is reported');
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);
        $items = collect($report['items'])->keyBy(fn ($item) => $item['title']);
        $this->assertSame(['Approve the workbook: Budget 2027', 'Approve the workbook: Forecast'], $items->keys()->all(), 'Not the approved one, nor another company\'s');

        $budgetItem = $items['Approve the workbook: Budget 2027'];
        $this->assertSame(['approval', 'high', 'person', self::OWNER], [$budgetItem['kind'], $budgetItem['priority'], $budgetItem['audience'], $budgetItem['person']]);
        $this->assertSame(route('spreadsheets.show', $budget->id), $budgetItem['url']);
        $this->assertStringNotContainsString('totals', json_encode($report), 'The note is not sent');
        $this->assertSame('approvers', $items['Approve the workbook: Forecast']['audience'], 'The owner asked, so another keeper decides');

        $this->assertSame(['Waiting for approval' => 2, 'Approved and sealed' => 1, 'Changed this week' => 4, 'Workbooks' => 4],
            collect($report['summary'])->pluck('count', 'label')->all());
    }

    public function test_a_company_with_nothing_waiting_still_reports_its_figures(): void
    {
        $this->artisan('sheet:report-activity')->assertSuccessful();

        $this->assertSame([], $this->reports[0]['items']);
        $this->assertSame([0, 0, 0, 0], collect($this->reports[0]['summary'])->pluck('count')->all());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->artisan('sheet:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('sheet:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, 'sheet:report-activity'));
        $this->assertNotNull($event, 'sheet:report-activity is scheduled');
        $this->assertSame('29 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only');
    }
}
