<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\ExchangeRateFetcher;
use Illuminate\Console\Command;

class FetchExchangeRates extends Command
{
    protected $signature = 'exchange-rates:fetch';

    protected $description = 'Store today\'s exchange rates for companies that turned on automatic rates';

    public function handle(ExchangeRateFetcher $fetcher): int
    {
        $total = 0;

        Company::withoutGlobalScopes()->where('auto_exchange_rates', true)->get()->each(function (Company $company) use ($fetcher, &$total) {
            try {
                $total += $fetcher->fetchFor($company);
            } catch (\Throwable $e) {
                $this->warn("Company {$company->id}: {$e->getMessage()}");
            }
        });

        $this->info("Stored {$total} exchange rate(s).");

        return self::SUCCESS;
    }
}
