<?php

namespace Database\Seeders;

use App\Models\Expense;
use App\Models\JournalEntryLine;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * "Write a script to insert historical Manual Journal Entries (where the
 * source is 'Manual' and the debit is an Expense) into the expenses
 * table so they show up in the Expense tab. Do NOT create new General
 * Ledger entries. Link them using a linked_journal_entry_id" — a manual
 * journal entry debiting an expense-type account (e.g. "paid for fuel,
 * dr Operating Expenses / cr Cash" entered through Accounting > Manual
 * Journal Entries rather than the Expenses screen) was already correctly
 * posted to the GL, but has no row in `expenses` at all, so it never
 * shows up on the Expense tab, the Expenses report, or anywhere else
 * that reads from that table rather than the GL directly.
 *
 * One Expense row per matching debit line (a single manual entry can
 * debit more than one expense account in one posting — e.g. splitting
 * one payment across two categories — each becomes its own row, all
 * sharing the same linked_journal_entry_id). Never calls
 * LedgerPostingService::postExpense(): the GL entry already exists
 * (the manual entry itself), and this must not duplicate it —
 * ExpenseController::update() also knows to skip reposting a row with
 * linked_journal_entry_id set, for the same reason.
 *
 * Run it yourself, after taking a database backup:
 *   php artisan db:seed --class="Database\\Seeders\\ManualJournalEntryExpenseBackfillSeeder"
 *
 * Idempotent: a line already backfilled (same journal entry + account +
 * amount already linked) is skipped, so running this more than once
 * never creates duplicate Expense rows.
 */
class ManualJournalEntryExpenseBackfillSeeder extends Seeder
{
    public function run(): void
    {
        $lines = JournalEntryLine::withoutGlobalScopes()
            ->whereHas('journalEntry', fn ($q) => $q->where('source_type', 'manual'))
            ->whereHas('account', fn ($q) => $q->where('type', 'expense'))
            ->where('debit', '>', 0)
            ->with(['journalEntry', 'account'])
            ->get();

        $created = 0;
        $skipped = 0;

        foreach ($lines as $line) {
            $entry = $line->journalEntry;

            if (! $entry) {
                continue;
            }

            $alreadyBackfilled = Expense::withoutGlobalScopes()
                ->where('linked_journal_entry_id', $entry->id)
                ->where('account_id', $line->account_id)
                ->whereRaw('ABS(gross_amount - ?) < 0.01', [(float) $line->debit])
                ->exists();

            if ($alreadyBackfilled) {
                $skipped++;

                continue;
            }

            Expense::create([
                'company_id' => $entry->company_id,
                'account_id' => $line->account_id,
                'vendor_name' => Str::limit($line->memo ?: $entry->description, 255, ''),
                'description' => $entry->description,
                'amount' => $line->debit,
                'gross_amount' => $line->debit,
                'vat_amount' => 0,
                'tax_category' => 'zero_rated',
                'expense_date' => $entry->entry_date,
                'status' => 'approved',
                'linked_journal_entry_id' => $entry->id,
            ]);
            $created++;
        }

        $this->command?->info("Backfilled {$created} expense(s) from manual journal entries ({$skipped} already backfilled, skipped).");
    }
}
