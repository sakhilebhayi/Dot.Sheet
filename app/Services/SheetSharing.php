<?php

namespace App\Services;

use App\Models\Spreadsheet;
use App\Models\SpreadsheetInvitation;
use App\Models\Team;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who can reach a spreadsheet, in both editors. An account with a proven address gets access at once.
 * Anyone else gets an invitation, a link that someone has to pass on: nothing is sent by email.
 */
class SheetSharing
{
    public function __construct(private TemplateCopies $copies) {}

    public const PERMISSIONS = ['view', 'comment', 'edit', 'admin'];

    public const OWNER_MESSAGE = 'Cannot share with the owner account.';

    public const SELF_MESSAGE = 'You cannot change your own access. Ask the owner.';

    public const PLACE_OWNER_MESSAGE = 'Only the owner can move a workbook.';

    public const PLACE_TEAM_MESSAGE = 'You cannot add a workbook to that team.';

    public const NOT_A_TEMPLATE_MESSAGE = 'This is not offered as a template.';

    public const TEMPLATE_TEAM_MESSAGE = 'Move this to a team first. A template is offered to a team.';

    /**
     * Everything the panel shows. The links in it are only for people who may manage sharing.
     *
     * @return array<string, mixed>
     */
    public function state(Spreadsheet $spreadsheet, int $viewerId): array
    {
        $owner = User::find($spreadsheet->owner_id);
        $members = $spreadsheet->team?->users()->count() ?? 0;

        return [
            'owner' => ['name' => $owner?->name, 'email' => $owner?->email, 'you' => $spreadsheet->owner_id === $viewerId],
            'team' => $members > 0 ? ['name' => $spreadsheet->team->name, 'members' => $members] : null,
            'place' => [
                'team_id' => $spreadsheet->team_id,
                'name' => $spreadsheet->team?->name,
                'can_move' => (bool) User::find($viewerId)?->can('changePlace', $spreadsheet),
                'teams' => $this->teamsFor($viewerId),
            ],
            'template' => (bool) $spreadsheet->is_template,
            // T5: when the copy new workbooks start from was saved.
            'template_taken' => $spreadsheet->is_template ? $this->copies->takenAt($spreadsheet)?->toIso8601String() : null,
            'people' => $spreadsheet->sharedUsers()->orderBy('users.name')->get(['users.id', 'users.name', 'users.email'])
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'permission' => $user->getRelationValue('pivot')->permission,
                    'you' => $user->id === $viewerId,
                ])->all(),
            'waiting' => $spreadsheet->invitations()->whereNull('accepted_at')->latest()->get()
                ->map(fn (SpreadsheetInvitation $invite) => [
                    'id' => $invite->id,
                    'email' => $invite->email,
                    'permission' => $invite->permission,
                    'expires_at' => $invite->expires_at?->toIso8601String(),
                    'expired' => $invite->isExpired(),
                    'link' => route('spreadsheets.invitations.accept', $invite->token),
                ])->all(),
            'link' => [
                'enabled' => (bool) $spreadsheet->public_enabled,
                'active' => $spreadsheet->publicLinkIsActive(),
                'url' => $spreadsheet->public_enabled && $spreadsheet->public_token ? route('spreadsheets.public', $spreadsheet->public_token) : null,
                'expires_at' => $spreadsheet->public_expires_at?->toIso8601String(),
            ],
        ];
    }

    /**
     * @return bool true when they have access now, false when an invitation waits for them
     *
     * @throws ShareRefused
     */
    public function share(Spreadsheet $spreadsheet, User $by, string $email, string $permission, int $days): bool
    {
        $email = strtolower(trim($email));

        if (strcasecmp($email, (string) User::whereKey($spreadsheet->owner_id)->value('email')) === 0) {
            throw new ShareRefused(self::OWNER_MESSAGE);
        }
        if (strcasecmp($email, (string) $by->email) === 0) {
            throw new ShareRefused(self::SELF_MESSAGE);
        }

        // An account whose address is proven gets access at once. Anyone else, including an account that
        // changed to this address and has not proven it, accepts an invitation sent to the address.
        $existingUser = User::whereRaw('lower(email) = ?', [$email])->whereNotNull('email_verified_at')->first();
        if ($existingUser) {
            $already = $spreadsheet->sharedUsers()->where('users.id', $existingUser->id)->exists();
            $spreadsheet->sharedUsers()->syncWithoutDetaching([$existingUser->id => ['permission' => $permission]]);
            if (! $already) {
                app(AccountNotices::class)->shared($spreadsheet, $by, $existingUser, $permission);
            }

            return true;
        }

        // One open invitation for one address: two people inviting it at once take turns, because no index can hold that rule.
        StructureVersion::inTurn($spreadsheet->id, fn () => SpreadsheetInvitation::updateOrCreate(
            ['spreadsheet_id' => $spreadsheet->id, 'email' => $email, 'accepted_at' => null],
            ['invited_by' => $by->id, 'permission' => $permission, 'token' => Str::random(48), 'expires_at' => now()->addDays($days)],
        ));

        return false;
    }

    /**
     * @throws ShareRefused
     */
    public function setPermission(Spreadsheet $spreadsheet, int $userId, string $permission, int $byId): void
    {
        $this->refuseOwnAccess($userId, $byId);
        if ($spreadsheet->sharedUsers()->updateExistingPivot($userId, ['permission' => $permission]) > 0) {
            app(AccountNotices::class)->accessChanged($spreadsheet, User::find($byId), $userId, $permission);
        }
    }

    /**
     * @throws ShareRefused
     */
    public function remove(Spreadsheet $spreadsheet, int $userId, int $byId): void
    {
        $this->refuseOwnAccess($userId, $byId);
        if ($spreadsheet->sharedUsers()->detach($userId) > 0) {
            app(AccountNotices::class)->accessChanged($spreadsheet, User::find($byId), $userId, null);
        }
    }

    /**
     * Turning the link off keeps its address, so turning it on again brings back the same link. Only a new
     * link retires the old one.
     */
    /**
     * Give a workbook to a team, or take it back. Anyone in the team then reaches it by their role there.
     *
     * @throws ShareRefused
     */
    public function setPlace(Spreadsheet $spreadsheet, User $user, ?int $teamId): void
    {
        if (! $user->can('changePlace', $spreadsheet)) {
            throw new ShareRefused(self::PLACE_OWNER_MESSAGE);
        }

        if ($teamId !== null && ! in_array($teamId, array_column($this->teamsFor($user->id), 'id'), true)) {
            throw new ShareRefused(self::PLACE_TEAM_MESSAGE);
        }

        $moved = $spreadsheet->team_id !== $teamId;
        $spreadsheet->update(['team_id' => $teamId, 'is_template' => $teamId !== null && $spreadsheet->is_template]);

        // T5: the template copy belongs to the team. Moved to another team, the new team gets a copy of its own;
        // taken out of teams, it is no longer a template and the copy goes.
        if ($moved) {
            $this->copyFor($spreadsheet->refresh(), $spreadsheet->is_template);
        }
    }

    /**
     * @throws ShareRefused
     */
    public function setTemplate(Spreadsheet $spreadsheet, bool $on): void
    {
        if ($on && $spreadsheet->team_id === null) {
            throw new ShareRefused(self::TEMPLATE_TEAM_MESSAGE);
        }

        $this->copyFor($spreadsheet, $on);
        $spreadsheet->update(['is_template' => $on]);
    }

    /**
     * T5: save the workbook as it is now as the copy the team's new workbooks start from.
     *
     * @throws ShareRefused
     */
    public function updateTemplate(Spreadsheet $spreadsheet): void
    {
        if (! $spreadsheet->is_template) {
            throw new ShareRefused(self::NOT_A_TEMPLATE_MESSAGE);
        }

        $this->copyFor($spreadsheet, true);
    }

    /**
     * Take the template copy (replacing any earlier one) or drop it.
     *
     * @throws ShareRefused
     */
    private function copyFor(Spreadsheet $spreadsheet, bool $offered): void
    {
        try {
            DB::transaction(fn () => $offered ? $this->copies->take($spreadsheet) : $this->copies->drop($spreadsheet), StructureVersion::MOST_TRIES);
        } catch (DuplicateRefused $refused) {
            throw new ShareRefused($refused->getMessage().' Make it smaller to offer it as a template.');
        }
    }

    /**
     * The teams this person may place a workbook in.
     *
     * @return list<array{id: int, name: string}>
     */
    private function teamsFor(int $viewerId): array
    {
        $viewer = User::find($viewerId);
        if ($viewer === null) {
            return [];
        }

        $teams = $viewer->allTeams()->filter(fn (Team $team) => $viewer->can('createSpreadsheet', $team));

        return $teams->map(fn (Team $team) => ['id' => (int) $team->id, 'name' => (string) $team->name])->values()->all();
    }

    public function setLink(Spreadsheet $spreadsheet, bool $enabled, ?CarbonInterface $expiresAt): void
    {
        if ($enabled && ! $spreadsheet->public_token) {
            $spreadsheet->public_token = Str::random(40);
        }

        $spreadsheet->public_enabled = $enabled;
        // A time keeps its moment: Eloquent writes the clock digits as they stand, in whatever zone they came.
        $spreadsheet->public_expires_at = $expiresAt === null ? null : Carbon::instance($expiresAt)->setTimezone((string) config('app.timezone'));
        $spreadsheet->save();
    }

    public function newLink(Spreadsheet $spreadsheet): void
    {
        $spreadsheet->public_token = Str::random(40);
        $spreadsheet->public_enabled = true;
        $spreadsheet->save();
    }

    /** One slip here locks them out, and only someone else can let them back in. */
    private function refuseOwnAccess(int $userId, int $byId): void
    {
        if ($userId === $byId) {
            throw new ShareRefused(self::SELF_MESSAGE);
        }
    }
}
