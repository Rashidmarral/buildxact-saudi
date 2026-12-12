<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Price lists are opt-in: nothing about them is reachable until the company
 * turns them on under Settings.
 */
class EnsurePriceListsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->company?->price_lists_enabled) {
            return redirect()->route('app.settings.index')
                ->with('error', __('Price lists are switched off. Enable them in Settings first.'));
        }

        return $next($request);
    }
}
