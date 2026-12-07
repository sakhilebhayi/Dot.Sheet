<?php

namespace App\Actions\Ecosystem;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a person's companies here in step with InfoDot while they work, not only when they sign in (R-81).
 *
 * The central sign-in says who the person is and nothing about their companies. This reads the rest from InfoDot (the
 * package keeps the answer for a minute) and, when the answer differs from the one applied last:
 * - joins the person to the companies InfoDot lists, with InfoDot's role and name, through the same sync the older
 *   sign-in uses (an owner or administrator creates the company's team here; a member joins one that exists);
 * - for a company they hold here that InfoDot no longer lists, asks InfoDot's membership question and lets
 *   RecheckCompanyMembership remove them, so leaving always happens one way (workbooks pass to the owner, the person is
 *   told, ownership passes on when the owner left) and never on this answer alone.
 *
 * The business InfoDot says is active becomes the current team at sign-in only. During a session the person stays
 * where they are unless they lose that company.
 */
class FollowInfoDotContext
{
    /** Connect is off, the account is not linked to InfoDot, or InfoDot does not know the person: nothing was read or changed. */
    public const SKIPPED = 'skipped';

    public const UNCHANGED = 'unchanged';

    public const APPLIED = 'applied';

    /** InfoDot says the person is suspended or unverified: the caller ends the session. */
    public const ENDED = 'ended';

    public function __construct(private PersonContext $context, private SyncTeamsFromInfoDot $sync, private RecheckCompanyMembership $recheck) {}

    /**
     * @throws ConnectUnavailable when InfoDot cannot be reached and no recent answer is held
     */
    public function __invoke(User $user, bool $atSignIn = false): string
    {
        $uuid = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $uuid === '') {
            return self::SKIPPED;
        }

        $context = $this->context->for($uuid);

        if ($context === null) {
            return self::SKIPPED;
        }

        if (($context['person']['status'] ?? null) !== 'active') {
            return self::ENDED;
        }

        $identity = self::identity($context);
        $fingerprint = hash('sha256', (string) json_encode($identity));
        $key = 'dotconnect:applied:'.$user->getKey();

        if (! $atSignIn && Cache::get($key) === $fingerprint) {
            return self::UNCHANGED;
        }

        ($this->sync)($user, $identity, followActive: $atSignIn, revoke: false);

        $listed = array_column($identity['teams'], 'uuid');

        foreach ($user->allTeams() as $team) {
            if ($team instanceof Team && ! $team->personal_team && filled($team->infodot_team_uuid) && ! in_array($team->infodot_team_uuid, $listed, true)) {
                ($this->recheck)($user, $team);
            }
        }

        // What InfoDot says about the personal workspace is kept for the session, as the older sign-in keeps it.
        $personal = SyncTeamsFromInfoDot::personalEntitled($identity);

        if (request()->hasSession()) {
            $personal === null
                ? request()->session()->forget(EnsureCompanyEntitled::PERSONAL)
                : request()->session()->put(EnsureCompanyEntitled::PERSONAL, $personal);
        }

        Cache::put($key, $fingerprint, 86400);

        return self::APPLIED;
    }

    /**
     * The context in the shape the sign-in sync already reads: one entry per company with the role older platforms
     * understand and whether the company may use Dot.Sheet.
     *
     * @param  array<string, mixed>  $context
     * @return array{teams: list<array<string, mixed>>, current_team_uuid: ?string}
     */
    private static function identity(array $context): array
    {
        $teams = [];

        foreach ((array) ($context['companies'] ?? []) as $company) {
            if (! is_array($company) || blank($company['uuid'] ?? null)) {
                continue;
            }

            $teams[] = [
                'uuid' => (string) $company['uuid'],
                'name' => (string) ($company['name'] ?? ''),
                'personal' => (bool) ($company['personal'] ?? false),
                'role' => (string) ($company['role'] ?? ''),
                'entitled' => ($company['access']['allowed'] ?? false) === true,
                'access' => is_string($company['access']['reason'] ?? null) ? $company['access']['reason'] : null,
            ];
        }

        $active = $context['active_company_uuid'] ?? null;

        return ['teams' => $teams, 'current_team_uuid' => is_string($active) && $active !== '' ? $active : null];
    }
}
