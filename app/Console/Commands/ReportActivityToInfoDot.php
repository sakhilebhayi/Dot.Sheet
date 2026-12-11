<?php

namespace App\Console\Commands;

use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Models\WorkbookApproval;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, which of its workbooks wait for approval, and the figures for its
 * Dot.Sheet card. A workbook waits when its latest approval step is "waiting" (WorkbookApprovals::latest). Its keepers decide: the
 * workbook's owner, and anyone it is shared with as an admin, never the person who asked. The item goes to the owner when they signed
 * in through InfoDot and did not ask themselves; otherwise to the company's owners and admins.
 *
 * Each report is the company's whole current set ("complete"), so a decided or withdrawn request drops out on the next run. Nothing runs
 * while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'sheet:report-activity';

    protected $description = 'Send each linked company\'s workbooks waiting for approval to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $latest = $this->latestSteps($team);
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team, $latest),
                        'complete' => true,
                        'summary' => $this->summary($team, $latest),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Sheet on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The latest approval step of each of the company's workbooks that has one, keyed by workbook id.
     *
     * @return Collection<int, WorkbookApproval>
     */
    private function latestSteps(Team $team): Collection
    {
        $workbooks = Spreadsheet::query()->where('team_id', $team->id)->select('id');
        $ids = WorkbookApproval::query()->whereIn('spreadsheet_id', $workbooks)->groupBy('spreadsheet_id')->selectRaw('max(id) as id');

        return WorkbookApproval::query()->whereIn('id', $ids)->get()->keyBy('spreadsheet_id');
    }

    /**
     * The company's figures for its Dot.Sheet card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @param  Collection<int, WorkbookApproval>  $latest
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team, Collection $latest): array
    {
        $waiting = $latest->where('state', WorkbookApproval::WAITING)->count();
        $approved = $latest->where('state', WorkbookApproval::APPROVED)->count();
        $workbooks = Spreadsheet::query()->where('team_id', $team->id)->count();
        $changed = Spreadsheet::query()->where('team_id', $team->id)->where('updated_at', '>=', now()->subDays(7))->count();

        return [
            ['label' => 'Waiting for approval', 'count' => $waiting, 'tone' => $waiting > 0 ? 'attention' : 'normal', 'url' => route('dashboard')],
            ['label' => 'Approved and sealed', 'count' => $approved, 'tone' => 'normal', 'url' => route('dashboard')],
            ['label' => 'Changed this week', 'count' => $changed, 'tone' => 'normal', 'url' => route('dashboard')],
            ['label' => 'Workbooks', 'count' => $workbooks, 'tone' => 'normal', 'url' => route('dashboard')],
        ];
    }

    /**
     * @param  Collection<int, WorkbookApproval>  $latest
     * @return list<array<string, string>>
     */
    private function items(Team $team, Collection $latest): array
    {
        $waiting = $latest->where('state', WorkbookApproval::WAITING)->sortBy('id')->take(self::LIMIT);
        $workbooks = Spreadsheet::query()->whereIn('id', $waiting->keys())->get()->keyBy('id');
        $people = User::query()->whereIn('id', $workbooks->pluck('owner_id'))->whereNotNull('infodot_user_uuid')->pluck('infodot_user_uuid', 'id');

        return $waiting->map(function (WorkbookApproval $step) use ($workbooks, $people) {
            $workbook = $workbooks->get($step->spreadsheet_id);
            $asked = CarbonImmutable::instance($step->created_at ?? now());
            $owner = $workbook !== null && $workbook->owner_id !== $step->requested_by ? $people->get($workbook->owner_id) : null;

            return array_filter([
                'id' => 'approval-'.$step->spreadsheet_id.'-'.$step->id,
                'title' => mb_substr('Approve the workbook: '.($workbook->name ?? 'a workbook'), 0, 160),
                'what' => 'Asked on '.$asked->format('j M'),
                'kind' => 'approval',
                'url' => route('spreadsheets.show', $step->spreadsheet_id),
                'at' => $asked->toIso8601String(),
                'priority' => 'high',
                'audience' => $owner !== null ? 'person' : 'approvers',
                'person' => $owner,
            ], fn ($value) => $value !== null);
        })->values()->all();
    }
}
