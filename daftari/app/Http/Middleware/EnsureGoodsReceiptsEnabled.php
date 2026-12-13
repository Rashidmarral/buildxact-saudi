<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Goods receipts / 3-way matching are opt-in per company (Settings). */
class EnsureGoodsReceiptsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->company?->goods_receipts_enabled) {
            return redirect()->route('app.settings.index')
                ->with('error', __('Goods receipts are switched off. Enable them in Settings first.'));
        }

        return $next($request);
    }
}
