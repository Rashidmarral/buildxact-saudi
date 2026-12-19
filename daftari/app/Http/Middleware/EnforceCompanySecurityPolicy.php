<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Two opt-in, per-company security rules (both off unless the owner turns
 * them on in Settings):
 *
 *  - Two-factor required: once the grace period set when the rule was
 *    switched on has passed, a user it applies to (the owner, or everyone)
 *    who has no authenticator app is sent to the two-factor setup page and
 *    can't use anything else until they finish.
 *  - Idle timeout: a user with no activity for the chosen number of minutes
 *    is signed out and sent to the login page.
 *
 * A platform admin impersonating a company is exempt from both.
 */
class EnforceCompanySecurityPolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $company = $user?->company;

        if (! $user || ! $company || $request->session()->has('impersonator_id')) {
            return $next($request);
        }

        if ($company->idle_timeout_minutes) {
            $last = (int) $request->session()->get('last_activity_at', 0);
            $limit = $company->idle_timeout_minutes * 60;

            if ($last > 0 && (time() - $last) > $limit) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($request->expectsJson()) {
                    return response()->json(['message' => __('You were signed out after being inactive.')], 401);
                }

                return redirect()->route('login')->with('status', __('You were signed out after being inactive. Please sign in again.'));
            }

            $request->session()->put('last_activity_at', time());
        }

        if ($this->twoFactorRequiredFor($user, $company)
            && ! $user->hasTwoFactorEnabled()
            && ! $request->routeIs('app.settings.two-factor*', 'app.settings.sessions.*', 'logout')) {
            return redirect()->route('app.settings.two-factor')
                ->with('error', __('Your company requires two-factor authentication. Set it up to continue.'));
        }

        return $next($request);
    }

    private function twoFactorRequiredFor($user, $company): bool
    {
        if (! $company->require_two_factor
            || ! $company->two_factor_enforce_from
            || $company->two_factor_enforce_from->isFuture()) {
            return false;
        }

        return $company->require_two_factor === 'all' || $user->isOwner();
    }
}
