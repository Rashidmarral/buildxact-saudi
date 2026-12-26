<?php

namespace App\Models\Concerns;

use Illuminate\Http\Request;

/**
 * Records when a customer opens the public link of a document. Staff opening
 * the link while signed in, link-preview bots (WhatsApp, Slack, crawlers) and
 * HEAD requests are ignored so "viewed" means a person looked at it.
 */
trait TracksCustomerViews
{
    public function recordCustomerView(Request $request): void
    {
        if ($request->user() || $request->isMethod('HEAD')) {
            return;
        }

        $agent = strtolower((string) $request->userAgent());
        if ($agent === '' || preg_match('/bot|crawl|spider|preview|whatsapp|slack|facebookexternalhit|telegram|curl|wget|python-requests|headless/', $agent)) {
            return;
        }

        $now = now();
        static::withoutGlobalScopes()->where('id', $this->id)->update([
            'first_viewed_at' => $this->first_viewed_at ?? $now,
            'last_viewed_at' => $now,
            'view_count' => \Illuminate\Support\Facades\DB::raw('view_count + 1'),
        ]);
    }
}
