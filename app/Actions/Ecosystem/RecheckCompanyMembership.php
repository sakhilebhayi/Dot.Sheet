<?php

namespace App\Actions\Ecosystem;

use App\Models\Team;
use App\Models\User;
use App\Services\AccountNotices;
use App\Services\InfoDot\CompanyMembership;
use App\Services\TeamDeparture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Jetstream\Events\TeamMemberRemoved;

/**
 * R-1: company membership follows InfoDot on the enforced sign-in, not only on the legacy launch. For each company team
 * a person belongs to here (a team linked to InfoDot, not their own personal one), InfoDot is asked whether they are
 * still a member: if not, they leave the team here exactly as if a team admin had removed them (their workbooks pass to
 * the team owner); if so, their role follows InfoDot's (SyncTeamsFromInfoDot::localRole). An unclear answer changes
 * nothing. A person who owns the team here cannot be detached; that is logged for a person to sort out.
 */
class RecheckCompanyMembership
{
    public function __construct(private CompanyMembership $membership) {}

    /**
     * @param  Team|null  $only  check this team only (the middleware's current company); every linked team when null
     * @return list<int> ids of the teams the person was removed from
     */
    public function __invoke(User $user, ?Team $only = null): array
    {
        $person = (string) $user->infodot_user_uuid;
        if ($person === '' || ! config('ecosystem.infodot.entitlement_check', true)) {
            return [];
        }

        $teams = $only !== null ? collect([$only]) : $user->allTeams();
        $removed = [];

        foreach ($teams as $team) {
            if (! $team instanceof Team || $team->personal_team || blank($team->infodot_team_uuid) || ! $user->belongsToTeam($team)) {
                continue;
            }

            $answer = $this->membership->of((string) $team->infodot_team_uuid, $person);

            if ($answer['state'] === CompanyMembership::NOT_MEMBER) {
                if ($team->user_id === $user->id) {
                    Log::warning('InfoDot says the local owner of a company team is no longer a member; left for a person to sort out.', ['team_id' => $team->id, 'user_id' => $user->id]);

                    continue;
                }

                // The same steps as a team admin's removal (RemoveTeamMember), so nothing differs but who decided.
                DB::transaction(function () use ($team, $user) {
                    $team->removeUser($user);
                    app(TeamDeparture::class)->handOver($team, $user);
                });
                app(AccountNotices::class)->teamRole($team, $user, null);
                TeamMemberRemoved::dispatch($team, $user);
                $removed[] = $team->id;
                Log::info('Removed from a company team: InfoDot no longer lists this person as a member.', ['team_id' => $team->id, 'user_id' => $user->id]);
            } elseif ($answer['state'] === CompanyMembership::MEMBER && $team->user_id !== $user->id) {
                $role = SyncTeamsFromInfoDot::localRole((string) $answer['role']);
                $current = DB::table('team_user')->where('team_id', $team->id)->where('user_id', $user->id)->value('role');
                if ($current !== $role) {
                    $team->users()->updateExistingPivot($user->id, ['role' => $role]);
                }
            }
        }

        if ($removed !== []) {
            $user->unsetRelation('teams')->unsetRelation('ownedTeams')->unsetRelation('currentTeam');
            if (in_array((int) $user->current_team_id, $removed, true)) {
                $personal = $user->ownedTeams()->where('personal_team', true)->first();
                $personal ? $user->switchTeam($personal) : $user->forceFill(['current_team_id' => null])->save();
                $user->unsetRelation('currentTeam');
            }
        }

        return $removed;
    }
}
