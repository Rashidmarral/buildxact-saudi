<?php

namespace App\Services\Sales;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceJournalApplication;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Apply customer balance": settles an invoice against a credit that is already on the
 * customer's own ledger account — typically a prepayment recorded as a manual journal entry
 * (debit the bank, credit the customer) before the invoice was issued. Because that credit
 * already sits on the same account the invoice debits, nothing is posted to the ledger: the
 * invoice just records a payment that points back at the journal line, so the same credit
 * cannot be used twice. The purchase-side twin is SupplierBalanceService.
 *
 * Only lines of MANUAL journal entries are offered. A credit that came from a receipt voucher
 * deposit is applied through "Customer deposits", and a credit note or write-off already
 * reduces the invoice by its own route.
 */
class ClientBalanceService
{
    /** Statuses an invoice can take a payment in. */
    private const PAYABLE_STATUSES = ['sent', 'partially_paid', 'overdue'];

    /**
     * Credits on this customer's account from manual journal entries that have not been
     * fully used yet, newest first. Each row carries what is still available.
     *
     * @return Collection<int, object{line: JournalEntryLine, entry: JournalEntry, applied: float, remaining: float}>
     */
    public function candidates(Client $client): Collection
    {
        if (! $client->account_id) {
            return collect();
        }

        // An entry that was reversed no longer holds a credit, so it is not offered.
        $reversed = JournalEntry::withoutGlobalScopes()
            ->where('company_id', $client->company_id)->where('source_type', 'manual_reversal')->pluck('source_id');

        $lines = JournalEntryLine::query()
            ->where('account_id', $client->account_id)
            ->where('credit', '>', 0)
            ->whereHas('journalEntry', fn ($q) => $q->withoutGlobalScopes()
                ->where('company_id', $client->company_id)->where('source_type', 'manual')->whereNotIn('source_id', $reversed))
            ->with(['journalEntry' => fn ($q) => $q->withoutGlobalScopes()])
            ->get();

        $applied = InvoiceJournalApplication::withoutGlobalScopes()
            ->whereIn('journal_entry_line_id', $lines->pluck('id'))
            ->selectRaw('journal_entry_line_id, SUM(amount) as total')->groupBy('journal_entry_line_id')
            ->pluck('total', 'journal_entry_line_id');

        return $lines
            ->map(function (JournalEntryLine $line) use ($applied) {
                $used = round((float) ($applied[$line->id] ?? 0), 2);

                return (object) [
                    'line' => $line, 'entry' => $line->journalEntry, 'applied' => $used,
                    'remaining' => round((float) $line->credit - $used, 2),
                ];
            })
            ->filter(fn ($row) => $row->remaining > 0.004)
            ->sortByDesc(fn ($row) => $row->entry->entry_date->timestamp * 1000000 + $row->line->id)
            ->values();
    }

    /**
     * @param  array<int, float|string>  $amounts  journal line id => amount to use
     * @return array{count: int, total: float}
     *
     * @throws \DomainException with a message fit to show the user, when nothing was applied
     */
    public function apply(Invoice $invoice, array $amounts, ?int $userId): array
    {
        return DB::transaction(function () use ($invoice, $amounts, $userId) {
            // Re-read the invoice under a lock so two people applying at once cannot both fill the same balance.
            $invoice = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (! in_array($invoice->status, self::PAYABLE_STATUSES, true)) {
                throw new \DomainException(__('A customer balance can only be applied to an issued invoice that still has a balance due.'));
            }
            if ($invoice->currency && $invoice->currency !== $invoice->company->currency) {
                throw new \DomainException(__('This invoice is in :currency, so a journal credit in :base cannot be applied to it directly. Use Record payment on the invoice instead, which takes the exchange rate it was paid at.', [
                    'currency' => $invoice->currency, 'base' => $invoice->company->currency,
                ]));
            }
            if ($invoice->balanceDue() <= 0.004) {
                throw new \DomainException(__('This invoice has nothing left to pay.'));
            }

            $available = $this->candidates($invoice->client)->keyBy(fn ($row) => $row->line->id);

            $rows = collect($amounts)
                ->map(function ($amount, $lineId) use ($available) {
                    $row = $available->get((int) $lineId);
                    if (! $row) {
                        return null;
                    }
                    $use = round((float) $amount, 2);

                    if ($use > $row->remaining + 0.005) {
                        throw new \DomainException(__('Only :remaining is left on journal entry :entry — it was asked to apply :amount.', [
                            'remaining' => Money::format($row->remaining), 'entry' => $row->entry->entry_number, 'amount' => Money::format($use),
                        ]));
                    }

                    return $use > 0.004 ? ['row' => $row, 'amount' => $use] : null;
                })
                ->filter()->values();

            if ($rows->isEmpty()) {
                throw new \DomainException(__('The selected journal credit(s) are no longer available — they may already be used by another invoice, or the entry was reversed.'));
            }

            $total = round((float) $rows->sum('amount'), 2);
            if ($total > $invoice->balanceDue() + 0.01) {
                throw new \DomainException(__('These amounts total :total, more than the :balance still due on this invoice. Reduce one of the amounts and try again.', [
                    'total' => Money::format($total), 'balance' => Money::format($invoice->balanceDue()),
                ]));
            }

            foreach ($rows as ['row' => $row, 'amount' => $use]) {
                $payment = $invoice->invoicePayments()->create([
                    'amount' => $use,
                    'paid_at' => $row->entry->entry_date,
                    'method' => 'customer_balance',
                    'reference' => $row->entry->entry_number,
                ]);

                InvoiceJournalApplication::create([
                    'company_id' => $invoice->company_id, 'invoice_id' => $invoice->id, 'invoice_payment_id' => $payment->id,
                    'journal_entry_line_id' => $row->line->id, 'created_by' => $userId, 'amount' => $use,
                ]);
            }

            $invoice->amount_paid = $invoice->invoicePayments()->sum('amount');
            $invoice->status = $invoice->isFullyPaid() ? 'paid' : 'partially_paid';
            $invoice->save();

            return ['count' => $rows->count(), 'total' => $total];
        });
    }
}
