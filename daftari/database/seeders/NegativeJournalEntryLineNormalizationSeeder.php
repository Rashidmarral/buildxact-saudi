<?php

namespace Database\Seeders;

use App\Models\JournalEntryLine;
use Illuminate\Database\Seeder;

/**
 * "Existing Data: if there are already entries recorded as negative
 * debits (e.g. Debit -5000) as a temporary workaround, update them to
 * standard positive debits (Debit 5000) once this new logic is in
 * place." — Daftari's own code has never written a negative debit/credit
 * anywhere (every posting path builds plain positive amounts, and the
 * manual journal entry form validates debit/credit as min:0), so this is
 * a precaution for whatever a company's own data might already contain
 * from before this fix, not a known gap in the app itself.
 *
 * A negative debit of -5000 (with credit at 0) is economically identical
 * to a positive credit of 5000 on that same line, and vice versa — this
 * flips exactly that: a line with one side negative and the other
 * exactly zero gets that negative amount moved to the opposite column as
 * a positive one. A line that's negative on BOTH sides, or negative
 * alongside a non-zero other side, is a different and more ambiguous
 * kind of corruption that this deliberately leaves untouched and reports
 * instead of guessing how to fix.
 *
 * Run it yourself, after taking a database backup:
 *   php artisan db:seed --class="Database\\Seeders\\NegativeJournalEntryLineNormalizationSeeder"
 *
 * Idempotent: once a line's debit and credit are both >= 0, it's no
 * longer matched by either pass below, so running this again is a no-op.
 */
class NegativeJournalEntryLineNormalizationSeeder extends Seeder
{
    public function run(): void
    {
        $normalized = 0;

        JournalEntryLine::withoutGlobalScopes()
            ->where('debit', '<', 0)->where('credit', 0)
            ->each(function (JournalEntryLine $line) use (&$normalized) {
                $line->update(['debit' => 0, 'credit' => -$line->debit]);
                $normalized++;
            });

        JournalEntryLine::withoutGlobalScopes()
            ->where('credit', '<', 0)->where('debit', 0)
            ->each(function (JournalEntryLine $line) use (&$normalized) {
                $line->update(['credit' => 0, 'debit' => -$line->credit]);
                $normalized++;
            });

        $ambiguous = JournalEntryLine::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('debit', '<', 0)->orWhere('credit', '<', 0))
            ->count();

        $this->command?->info("Normalized {$normalized} journal entry line(s) with a negative debit or credit.");

        if ($ambiguous > 0) {
            $this->command?->warn("{$ambiguous} line(s) still have a negative debit or credit alongside a non-zero other side — left untouched; review these by hand.");
        }
    }
}
