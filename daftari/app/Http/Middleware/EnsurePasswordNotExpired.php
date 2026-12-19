<?php

namespace App\Http\Middleware;

use App\Support\PasswordPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * With a password expiry set on the company, a user whose password is older
 * than that is sent to Settings to change it before they can use anything
 * else. A user with no recorded change date starts their clock on their
 * first request, so switching the policy on never locks anyone out at once.
 */
class EnsurePasswordNotExpired
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->company?->password_expiry_days || $request->session()->has('impersonator_id')) {
            return $next($request);
        }

        if ($user->password_changed_at === null) {
            $user->forceFill(['password_changed_at' => now()])->saveQuietly();

            return $next($request);
        }

        if (! PasswordPolicy::isExpired($user->company, $user->password_changed_at)
            || $request->routeIs('app.settings.index', 'app.settings.password', 'logout')) {
            return $next($request);
        }

        return redirect(route('app.settings.index').'#security')
            ->with('error', __('Your password has expired. Set a new one to continue.'));
    }
}
