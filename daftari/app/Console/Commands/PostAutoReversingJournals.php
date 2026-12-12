<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\JournalEntry;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Console\Command;

class PostAutoReversingJournals extends Command
{
    protected $signature = 'journals:post-auto-reversals';

    protected $description = 'Post the mirrored reversing entry for every manual journal entry whose auto-reverse date has arrived';

    public function handle(LedgerPostingService $ledger): int
    {
        $due = JournalEntry::withoutGlobalScopes()
            ->where('source_type', 'manual')
            ->whereNotNull('auto_reverse_on')
            ->whereNull('auto_reversed_at')
            ->whereDate('auto_reverse_on', '<=', now()->toDateString())
            ->with('company')
            ->get()
            ->filter(fn (JournalEntry $entry) => $entry->company && $entry->company->isOperational());

        $posted = 0;

        foreach ($due as $entry) {
            try {
                // reverse() is a no-op when the entry was already reversed by
                // hand, so an accrual a user reversed early is simply marked
                // done here rather than reversed twice.
                $reversal = $ledger->reverse(
                    $entry->company,
                    'manual',
                    $entry->source_id,
                    __('Auto-reversal of :number', ['number' => $entry->entry_number]),
                    $entry->auto_reverse_on
                );

                $entry->forceFill(['auto_reversed_at' => now()])->save();

                if ($reversal) {
                    $posted++;
                    AuditLog::record('journal_entry.auto_reverse', $reversal, __('Auto-reversed journal entry ":number"', ['number' => $entry->entry_number]), null, null, null, $entry->company_id);
                }
            } catch (\Throwable $e) {
                // A locked period must not mark the entry done — it is
                // retried on the next run once the lock is moved.
                $this->error("Auto-reversal of {$entry->entry_number} failed: {$e->getMessage()}");
            }
        }

        $this->info("Posted {$posted} auto-reversing journal entry(ies).");

        return self::SUCCESS;
    }
}
