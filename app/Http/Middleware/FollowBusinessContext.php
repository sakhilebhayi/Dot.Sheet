<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, the companies they belong to follow InfoDot within about a minute.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on and the account is linked to InfoDot. It runs before the company check
 * (EnsureCompanyEntitled), which goes on asking about the company the person is working in exactly as before.
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.Sheet is not one of the
 * platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). A person InfoDot has
 * suspended is signed out.
 */
class FollowBusinessContext
{
    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! Connect::enabled() || ! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Log::info('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        return $next($request);
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->headers->has('X-Livewire')) {
            abort(401);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
