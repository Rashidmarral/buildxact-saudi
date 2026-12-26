<?php

namespace App\Console\Commands;

use App\Models\BankTransfer;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Console\Command;

class PostMissingBankTransfers extends Command
{
    protected $signature = 'bank:post-missing-transfers {--company= : Only this company id} {--apply : Post them (default is a dry run)}';

    protected $description = 'Post the ledger entry for bank-to-bank and cash-to-cash transfers recorded before those transfers started moving balances';

    public function handle(LedgerPostingService $ledger): int
    {
        $apply = (bool) $this->option('apply');
        $found = 0;

        $companies = Company::query()->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))->get();

        foreach ($companies as $company) {
            $transfers = BankTransfer::withoutGlobalScopes()
                ->with(['fromAccount', 'toAccount'])
                ->where('company_id', $company->id)
                // Only transfers that really took effect: voided, rejected and still-pending
                // ones must not be posted, and withoutGlobalScopes() also drops the soft-delete filter.
                ->where('status', 'issued')
                ->whereNull('deleted_at')
                ->orderBy('date')->orderBy('id')
                ->get();

            foreach ($transfers as $t) {
                if (! $t->fromAccount || ! $t->toAccount || $t->fromAccount->is_personal || $t->toAccount->is_personal) {
                    continue;
                }

                $has = JournalEntry::withoutGlobalScopes()
                    ->where('company_id', $company->id)->where('source_type', 'bank_transfer')->where('source_id', $t->id)->exists();

                if ($has || $t->fromAccount->glAccount()->id === $t->toAccount->glAccount()->id) {
                    continue;
                }

                $found++;
                $this->line(sprintf('%s #%d %s: %s -> %s %s', $company->name, $t->id, $t->date?->toDateString(), $t->fromAccount->name, $t->toAccount->name, number_format((float) $t->amount, 2)));

                if ($apply) {
                    $ledger->postBankTransfer($t);
                }
            }
        }

        $this->info($apply ? "Posted {$found} transfer(s)." : "{$found} transfer(s) would be posted. Re-run with --apply after taking a backup.");

        return self::SUCCESS;
    }
}
