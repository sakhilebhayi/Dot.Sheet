<?php

namespace App\Listeners;

use App\Actions\Ecosystem\RecheckCompanyMembership;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\CompanyMembership;
use Dot\Connect\Events\ConnectEventReceived;

/**
 * A change InfoDot has just told Dot.Sheet about (R-81).
 *
 * Someone removed from a company, or given another role: the remembered membership answer is dropped and InfoDot's own
 * membership question is asked now, so RecheckCompanyMembership applies it with its usual steps. The event is the
 * prompt, never the authority: nobody loses a company on an event alone. A company's new name is taken as it is.
 *
 * Someone added, or a new company, needs nothing here: the package has already dropped what it held for the person, so
 * their next page reads InfoDot again.
 */
class ApplyConnectEvent
{
    public function __construct(private RecheckCompanyMembership $recheck, private CompanyMembership $membership) {}

    public function handle(ConnectEventReceived $event): void
    {
        if (blank($event->companyUuid)) {
            return;
        }

        $team = Team::where('infodot_team_uuid', $event->companyUuid)->first();

        if (! $team) {
            return;
        }

        if (in_array($event->type, [ConnectEventReceived::MEMBER_REMOVED, ConnectEventReceived::MEMBER_ROLE_CHANGED], true) && filled($event->personUuid)) {
            $user = User::where('infodot_user_uuid', $event->personUuid)->first();

            if ($user) {
                $this->membership->forget((string) $event->companyUuid, (string) $event->personUuid);
                ($this->recheck)($user, $team);
            }

            return;
        }

        $name = $event->data['name'] ?? null;

        if ($event->type === ConnectEventReceived::COMPANY_UPDATED && is_string($name) && trim($name) !== '' && $team->name !== $name) {
            $team->forceFill(['name' => mb_substr($name, 0, 255)])->save();
        }
    }
}
