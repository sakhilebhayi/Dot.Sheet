<?php

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\RecheckCompanyMembership;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * What the shared sign-in package needs to know about Sheet's users table. Matching rules and the claim flow live in the
 * package; this class only reads and writes users. It never touches a password, two-factor settings or tokens; company
 * team membership is re-checked with InfoDot after each sign-in (RecheckCompanyMembership).
 */
class SheetProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // R-1: company teams are not in the OIDC token, so InfoDot is asked directly whether this person is still a member
        // of each company team they hold here; one they have left is removed now. An unclear answer changes nothing.
        if ($user instanceof User) {
            // R-81: with Connect on, the companies InfoDot lists are joined now and the person opens in the business they
            // are working in. If InfoDot cannot be asked they land where they were, and the next page asks again.
            try {
                app(FollowInfoDotContext::class)($user, atSignIn: true);
            } catch (Throwable $e) {
                report($e);
            }

            try {
                app(RecheckCompanyMembership::class)($user);
            } catch (Throwable $e) {
                report($e); // never stands between a person and signing in
            }
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if (! $user instanceof User) {
            return;
        }

        Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
    }
}
