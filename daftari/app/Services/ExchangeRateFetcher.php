<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Currency;
use App\Models\ExchangeRate;
use Illuminate\Support\Facades\Http;

/**
 * Pulls current rates from a public, key-less rate service. Only the company's
 * base-currency code is sent (in the URL) — no company or personal data.
 */
class ExchangeRateFetcher
{
    /** @return int number of currencies stored */
    public function fetchFor(Company $company): int
    {
        $base = strtoupper((string) $company->currency);
        $response = Http::timeout(15)->acceptJson()
            ->get(rtrim(config('services.exchange_rates.url'), '/').'/'.$base);

        if (! $response->ok()) {
            throw new \RuntimeException('Rate service returned HTTP '.$response->status());
        }

        $rates = $response->json('rates');
        if (! is_array($rates)) {
            throw new \RuntimeException('Rate service returned no rates.');
        }

        $stored = 0;
        $codes = Currency::query()->active()->pluck('code')->map(fn ($c) => strtoupper($c));

        foreach ($codes as $code) {
            // The service quotes foreign units per 1 base unit; we store base per 1 foreign.
            $perBase = (float) ($rates[$code] ?? 0);
            if ($code === $base || $perBase <= 0) {
                continue;
            }
            ExchangeRate::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $company->id, 'currency' => $code, 'rate_date' => now()->toDateString()],
                ['rate' => round(1 / $perBase, 6), 'source' => 'auto'],
            );
            $stored++;
        }

        return $stored;
    }
}
