<?php

namespace App\Services\InfoDot;

use App\Models\Team;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;

/**
 * Where a business is on its InfoDot journey (connected template library, owner decision 13 December 2026): the stage,
 * Start, Manage or Grow, and the level the business desk shows. The new workbook page puts the templates for that stage
 * first, with the reason.
 *
 * Read from the same person context as the company card (InfoDot's profile.journey), on the same terms: Connect on, the
 * account and a company team linked, and InfoDot giving the company's profile to Sheet. Anything else, an unknown stage,
 * or InfoDot out of reach: null, and the page shows no row.
 */
class CompanyJourney
{
    /** @var array<string, string> stage => what it is about, InfoDot's own words */
    public const STAGES = [
        'start' => 'From an idea to a business that trades.',
        'manage' => 'Running the business well every day.',
        'grow' => 'Growing, protecting and handing on the business.',
    ];

    public function __construct(private PersonContext $context) {}

    /** @return array{stage: string, stage_name: string, level: int|null, level_name: string|null}|null */
    public function for(User $user, Team $team): ?array
    {
        $person = (string) $user->infodot_user_uuid;
        $company = (string) $team->infodot_team_uuid;

        if (! Connect::enabled() || $person === '' || $company === '' || $team->personal_team || ! $user->belongsToTeam($team)) {
            return null;
        }

        try {
            $entry = $this->context->company($person, $company);
        } catch (ConnectUnavailable) {
            return null;
        }

        if (! is_array($entry) || ($entry['uuid'] ?? null) !== $company || ($entry['access']['allowed'] ?? false) !== true) {
            return null;
        }

        $journey = $entry['profile']['journey'] ?? null;
        $stage = is_array($journey) ? ($journey['stage'] ?? null) : null;

        if (! is_string($stage) || ! isset(self::STAGES[$stage])) {
            return null;
        }

        $level = $journey['level'] ?? null;
        $levelName = $journey['level_name'] ?? null;

        return [
            'stage' => $stage,
            'stage_name' => ucfirst($stage),
            'level' => is_int($level) && $level >= 1 && $level <= 6 ? $level : null,
            'level_name' => is_string($levelName) && trim($levelName) !== '' ? mb_substr(trim($levelName), 0, 80) : null,
        ];
    }
}
