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
 * nothing. When the person who leaves is the team's local owner, the team first passes to a remaining member InfoDot
 * confirms as the company's owner or admin; with no one confirmed, nothing changes and it is logged.
 */
class RecheckCompanyMembership
{
    public function __construct(private CompanyMembership $membership) {}

    /** At most this many members are asked about when looking for a new owner. */
    private const SUCCESSOR_CANDIDATES = 25;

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
                    // The local owner left the company: ownership passes to someone InfoDot confirms as the company's owner
                    // or admin, then they leave like anyone else. With nobody confirmed, nothing changes (logged).
                    if ($this->passOwnership($team, $user)) {
                        $removed[] = $team->id;
                    }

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
            $user->refresh();
            $user->unsetRelation('teams')->unsetRelation('ownedTeams')->unsetRelation('currentTeam');
            if (in_array((int) $user->current_team_id, $removed, true)) {
                $personal = $user->ownedTeams()->where('personal_team', true)->first();
                $personal ? $user->switchTeam($personal) : $user->forceFill(['current_team_id' => null])->save();
                $user->unsetRelation('currentTeam');
            }
        }

        return $removed;
    }

    /**
     * Hands the team to the first remaining member InfoDot confirms as owner or admin of the company (local admins asked
     * first), then removes the leaver with the usual steps. Returns false, changing nothing, when no one is confirmed.
     */
    private function passOwnership(Team $team, User $leaver): bool
    {
        $candidates = User::query()
            ->join('team_user', 'team_user.user_id', '=', 'users.id')
            ->where('team_user.team_id', $team->id)
            ->where('users.id', '!=', $leaver->id)
            ->whereNotNull('users.infodot_user_uuid')
            ->orderByRaw("case team_user.role when 'admin' then 0 when 'editor' then 1 else 2 end")
            ->orderBy('team_user.created_at')
            ->limit(self::SUCCESSOR_CANDIDATES)
            ->select('users.*')
            ->get();

        $successor = null;
        foreach ($candidates as $candidate) {
            $answer = $this->membership->of((string) $team->infodot_team_uuid, (string) $candidate->infodot_user_uuid);
            if ($answer['state'] === CompanyMembership::MEMBER && in_array(strtolower((string) $answer['role']), ['owner', 'admin'], true)) {
                $successor = $candidate;
                break;
            }
        }

        if ($successor === null) {
            Log::warning('InfoDot says the local owner of a company team is no longer a member, and no remaining member is confirmed as its owner or admin; ownership is left as it is.', ['team_id' => $team->id, 'user_id' => $leaver->id]);

            return false;
        }

        DB::transaction(function () use ($team, $leaver, $successor) {
            $team->forceFill(['user_id' => $successor->id])->save();
            $team->users()->detach($successor->id); // an owner holds the team without a membership row
            app(TeamDeparture::class)->handOver($team->fresh() ?? $team, $leaver);
        });
        app(AccountNotices::class)->teamRole($team, $leaver, null);
        app(AccountNotices::class)->teamRole($team, $successor, 'owner');
        TeamMemberRemoved::dispatch($team, $leaver);
        Log::info('Company team handed to a new owner: InfoDot no longer lists the previous owner as a member.', ['team_id' => $team->id, 'from' => $leaver->id, 'to' => $successor->id]);

        return true;
    }
}
