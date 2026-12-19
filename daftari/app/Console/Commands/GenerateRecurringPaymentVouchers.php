<?php

namespace App\Console\Commands;

use App\Models\RecurringPaymentVoucher;
use Illuminate\Console\Command;

class GenerateRecurringPaymentVouchers extends Command
{
    protected $signature = 'vouchers:generate-recurring';

    protected $description = 'Create a payment voucher for every active recurring payment whose run date has arrived';

    public function handle(): int
    {
        $due = RecurringPaymentVoucher::withoutGlobalScopes()
            ->where('status', 'active')
            ->whereDate('next_run_date', '<=', now()->toDateString())
            ->with(['company', 'supplier'])
            ->get()
            ->filter(fn (RecurringPaymentVoucher $r) => $r->company && $r->company->isOperational());

        $created = 0;

        foreach ($due as $recurring) {
            // A schedule that fell behind catches up one voucher per run date.
            while ($recurring->status === 'active' && $recurring->next_run_date->lte(now()->startOfDay())) {
                try {
                    $recurring->generateVoucher();
                    $created++;
                } catch (\Throwable $e) {
                    // Locked period, inactive bank account, etc.: keep the date and retry next run.
                    $this->error("Recurring payment #{$recurring->id} ({$recurring->title}) failed: {$e->getMessage()}");
                    break;
                }
            }
        }

        $this->info("Created {$created} payment voucher(s) from recurring payments.");

        return self::SUCCESS;
    }
}
