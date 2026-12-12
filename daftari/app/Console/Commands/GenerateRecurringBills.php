<?php

namespace App\Console\Commands;

use App\Models\RecurringBill;
use Illuminate\Console\Command;

class GenerateRecurringBills extends Command
{
    protected $signature = 'bills:generate-recurring';

    protected $description = 'Create a draft bill for every active recurring bill whose run date has arrived';

    public function handle(): int
    {
        $due = RecurringBill::withoutGlobalScopes()
            ->where('status', 'active')
            ->whereDate('next_run_date', '<=', now()->toDateString())
            ->with('company')
            ->get()
            ->filter(fn (RecurringBill $r) => $r->company && $r->company->isOperational());

        $created = 0;

        foreach ($due as $recurring) {
            // A schedule that fell behind catches up one bill per run date,
            // so a month missed isn't silently skipped.
            while ($recurring->status === 'active' && $recurring->next_run_date->lte(now()->startOfDay())) {
                try {
                    $recurring->generateBill();
                    $created++;
                } catch (\Throwable $e) {
                    $this->error("Recurring bill #{$recurring->id} ({$recurring->title}) failed: {$e->getMessage()}");
                    break;
                }
            }
        }

        $this->info("Created {$created} draft bill(s) from recurring bills.");

        return self::SUCCESS;
    }
}
