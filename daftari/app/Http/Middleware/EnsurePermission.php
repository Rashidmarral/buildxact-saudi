<?php

namespace App\Http\Middleware;

use App\Support\ViewOnlyAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    /**
     * Accepts more than one key ('permission:pos,restaurant') for a route
     * reachable via either module, passing as soon as any one matches —
     * see EnsureModuleEnabled's docblock for why (a POS sale receipt).
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user || ! collect($permissions)->contains(fn (string $permission) => $user->hasPermission($permission))) {
            abort(403);
        }

        // A view-only role opens the module but may not change anything in it.
        if (! ViewOnlyAccess::permits($request)
            && ! collect($permissions)->contains(fn (string $permission) => $user->canManage($permission))) {
            abort(403, __('Your role is view-only. You can see this but not create, change or delete anything.'));
        }

        return $next($request);
    }
}
