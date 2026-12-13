<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use App\Support\IpAllowlist;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces Company::$ip_allowlist on every signed-in request, so a session
 * that moves to (or was opened from) an address outside the list is ended,
 * not just refused at the login form. Platform admins impersonating a
 * company are exempt: they come from the admin side, not the company's network.
 */
class EnsureIpAllowed
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $list = $user?->company?->ip_allowlist;

        if (! $user || ! $list || $request->session()->has('impersonator_id') || IpAllowlist::allows($list, (string) $request->ip())) {
            return $next($request);
        }

        AuditLog::record('auth.blocked_ip', $user, __('Sign-in blocked: :ip is not on the company IP allowlist', ['ip' => $request->ip()]));
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors(['email' => __('Your company only allows sign-in from approved network addresses. Your address (:ip) is not on the list — ask your account owner.', ['ip' => $request->ip()])]);
    }
}
