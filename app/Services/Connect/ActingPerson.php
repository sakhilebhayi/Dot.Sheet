<?php

namespace App\Services\Connect;

use App\Models\Team;
use App\Models\User;
use Dot\Connect\Jwt\Pass;

/**
 * The person and business a pass names, as this app knows them (R-81). A pass says another platform is acting for
 * someone; what that someone may open is still decided here, by the same rules as when they sit at the sheet.
 */
final class ActingPerson
{
    private function __construct(public readonly ?User $user, public readonly ?Team $team) {}

    public static function from(Pass $pass): self
    {
        $team = $pass->companyUuid === null ? null : Team::query()->where('infodot_team_uuid', $pass->companyUuid)->first();
        $user = $pass->personUuid === null ? null : User::query()->where('infodot_user_uuid', $pass->personUuid)->first();

        return new self($user, $team);
    }

    /** The business is known here, the person is known here, and they are in it. */
    public function ok(): bool
    {
        return $this->user !== null && $this->team !== null && $this->user->belongsToTeam($this->team);
    }
}
