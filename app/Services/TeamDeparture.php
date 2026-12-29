<?php

namespace App\Services;

use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Support\WorkbookAudit;
use Illuminate\Support\Facades\DB;

/**
 * When someone leaves a team (removed by an admin, left on their own, or no longer listed by InfoDot),
 * the team's workbooks they created stay with the team: ownership passes to the team's owner, so the
 * person who left keeps no owner rights over company data. Any direct share they held on the team's
 * workbooks (view, comment, edit or admin) ends with their membership too, so leaving the company ends
 * every way in except public links, which stay until someone in the company turns them off.
 */
final class TeamDeparture
{
    /**
     * @return int how many workbooks were handed over
     */
    public function handOver(Team $team, User $leaver): int
    {
        $newOwnerId = (int) $team->user_id;
        if ($newOwnerId === $leaver->id) {
            return 0; // a team's owner cannot leave it
        }

        $newOwner = User::find($newOwnerId);

        return DB::transaction(function () use ($team, $leaver, $newOwner, $newOwnerId) {
            $workbooks = Spreadsheet::query()
                ->where('team_id', $team->id)
                ->where('owner_id', $leaver->id)
                ->get();

            foreach ($workbooks as $workbook) {
                $workbook->forceFill(['owner_id' => $newOwnerId])->save();
                WorkbookAudit::record(
                    $workbook,
                    $newOwner,
                    'Passed to the team owner',
                    'previous owner left the team: '.$leaver->name,
                );
            }

            $shared = Spreadsheet::query()
                ->where('team_id', $team->id)
                ->whereIn('id', DB::table('spreadsheet_user')->where('user_id', $leaver->id)->select('spreadsheet_id'))
                ->get();
            foreach ($shared as $workbook) {
                $workbook->sharedUsers()->detach($leaver->id);
                WorkbookAudit::record(
                    $workbook,
                    $newOwner,
                    'Access removed',
                    $leaver->name.' left the team',
                );
            }

            return $workbooks->count();
        }, StructureVersion::MOST_TRIES);
    }
}
