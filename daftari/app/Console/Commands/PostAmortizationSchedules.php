<?php

namespace App\Console\Commands;

use App\Models\AmortizationScheduleEntry;
use Illuminate\Console\Command;

class PostAmortizationSchedules extends Command
{
    protected $signature = 'amortization:post-due';

    protected $description = 'Post every prepaid-expense / deferred-revenue amortization period whose date has arrived';

    public function handle(): int
    {
        $due = AmortizationScheduleEntry::query()
            ->whereNull('posted_at')
            ->whereDate('period_date', '<=', now()->toDateString())
            ->whereHas('schedule', fn ($q) => $q->withoutGlobalScopes()->where('status', 'active'))
            ->with(['schedule' => fn ($q) => $q->withoutGlobalScopes()->with('company')])
            ->orderBy('period_date')->orderBy('period_no')
            ->get()
            ->filter(fn (AmortizationScheduleEntry $e) => $e->schedule?->company?->isOperational());

        $posted = 0;

        foreach ($due as $entry) {
            try {
                $entry->schedule->postEntry($entry);
                $posted++;
            } catch (\Throwable $e) {
                // Locked period / deactivated account: leave the period
                // unposted so tomorrow's run retries it.
                $this->error("Amortization #{$entry->schedule->id} period {$entry->period_no} failed: {$e->getMessage()}");
            }
        }

        $this->info("Posted {$posted} amortization period(s).");

        return self::SUCCESS;
    }
}
