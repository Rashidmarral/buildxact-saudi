<?php

namespace App\Http\Middleware;

use App\Support\ViewOnlyAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Safety net for the few write routes that carry no per-module permission
 * check: a user whose every role is view-only cannot change anything there
 * either. Modules guarded by the permission middleware are checked per
 * module in EnsurePermission, which also handles users with mixed roles.
 */
class EnforceViewOnlyRoles
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! ViewOnlyAccess::permits($request) && $user->isViewOnly()) {
            abort(403, __('Your role is view-only. You can see this but not create, change or delete anything.'));
        }

        return $next($request);
    }
}
