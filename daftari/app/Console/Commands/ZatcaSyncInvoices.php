<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Zatca\ZatcaSyncService;
use Illuminate\Console\Command;

/**
 * Batch-syncs pending invoices, credit notes, and debit notes to ZATCA for
 * every onboarded company whose chosen sync frequency matches the given
 * --frequency option. "instant" syncing happens separately (dispatched
 * right when a document is issued, see SyncInvoiceToZatca /
 * SyncCreditNoteToZatca / SyncDebitNoteToZatca jobs) — this command only
 * drives the batched hourly/daily/weekly cadences. "manual" companies are
 * never picked up here; they only sync via the dashboard's "Sync now"
 * button.
 */
class ZatcaSyncInvoices extends Command
{
    protected $signature = 'zatca:sync-invoices {--frequency=hourly : instant (safety-net sweep), hourly, daily, or weekly}';

    protected $description = 'Sync pending invoices, credit notes, and debit notes to ZATCA for companies on a matching scheduled sync frequency';

    public function handle(ZatcaSyncService $sync): int
    {
        $frequency = $this->option('frequency');

        $companies = Company::where('zatca_onboarding_status', 'onboarded')
            ->where('zatca_sync_frequency', $frequency)
            ->get()
            // A company that downgraded off the Phase 2 feature stays
            // marked 'onboarded' (its ZATCA credentials are still valid),
            // but isZatcaOnboarded() now returns false for it — skip here
            // rather than loop it into repeated "failed" log entries. Also
            // skip a suspended or subscription-lapsed company (security
            // audit finding D-0) — this command only runs automatically,
            // so it must not keep submitting real invoices on its behalf;
            // isOperational() isn't folded into isZatcaOnboarded() itself
            // because that method is shared with admin-initiated
            // retry/sync actions, which a Super Admin must still be able
            // to use for a suspended company.
            ->filter(fn (Company $company) => $company->isOperational() && $company->isZatcaOnboarded());

        if ($companies->isEmpty()) {
            $this->info("No onboarded companies on the '{$frequency}' sync frequency.");

            return self::SUCCESS;
        }

        foreach ($companies as $company) {
            // "instant" companies are normally submitted by a queued job the
            // moment a document is issued. That job does not retry a ZATCA
            // rejection or outage (submit() returns a failed log instead of
            // throwing) and does nothing at all while no queue worker is
            // running, so this sweep is the safety net that keeps a
            // simplified invoice inside ZATCA's 24-hour reporting window. It
            // leaves anything newer than 15 minutes to the queue.
            $aged = fn ($documents) => $frequency === 'instant'
                ? $documents->filter(fn ($document) => $document->created_at <= now()->subMinutes(15))->values()
                : $documents;

            $invoices = $aged($sync->pendingInvoices($company));
            $prepaymentInvoices = $aged($sync->pendingPrepaymentInvoices($company));
            $creditNotes = $aged($sync->pendingCreditNotes($company));
            $debitNotes = $aged($sync->pendingDebitNotes($company));

            if ($invoices->isEmpty() && $prepaymentInvoices->isEmpty() && $creditNotes->isEmpty() && $debitNotes->isEmpty()) {
                continue;
            }

            $cleared = 0;
            $failed = 0;

            foreach ($invoices as $invoice) {
                $log = $sync->submit($invoice);
                in_array($log->status, ['cleared', 'reported'], true) ? $cleared++ : $failed++;
            }

            foreach ($prepaymentInvoices as $prepaymentInvoice) {
                $log = $sync->submitPrepaymentInvoice($prepaymentInvoice);
                in_array($log->status, ['cleared', 'reported'], true) ? $cleared++ : $failed++;
            }

            foreach ($creditNotes as $creditNote) {
                $log = $sync->submitCreditNote($creditNote);
                in_array($log->status, ['cleared', 'reported'], true) ? $cleared++ : $failed++;
            }

            foreach ($debitNotes as $debitNote) {
                $log = $sync->submitDebitNote($debitNote);
                in_array($log->status, ['cleared', 'reported'], true) ? $cleared++ : $failed++;
            }

            $this->info("Company #{$company->id} ({$company->name}): {$cleared} synced, {$failed} failed.");
        }

        return self::SUCCESS;
    }
}
