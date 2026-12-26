<?php

namespace App\Services\Purchases;

use App\Models\Bill;
use App\Models\BillJournalApplication;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Supplier;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Apply supplier balance": settles a bill against a debit that is already on
 * the supplier's own ledger account — typically a prepayment recorded as a
 * manual journal entry (debit the supplier, credit the bank) before the bill
 * arrived. Because that debit already sits on the same account the bill credits,
 * nothing is posted to the ledger: the bill just records a payment that points
 * back at the journal line, so the same debit cannot be used twice.
 *
 * Only lines of MANUAL journal entries are offered. A debit that came from a
 * payment voucher is applied through "Link existing payment", and a purchase
 * return or contra settlement already reduces the bill by its own route.
 */
class SupplierBalanceService
{
    /**
     * Debits on this supplier's account from manual journal entries that have not
     * been fully used yet, newest first. Each row carries what is still available.
     *
     * @return Collection<int, object{line: JournalEntryLine, entry: JournalEntry, applied: float, remaining: float}>
     */
    public function candidates(Supplier $supplier): Collection
    {
        if (! $supplier->account_id) {
            return collect();
        }

        // An entry that was reversed no longer holds a debit, so it is not offered.
        $reversed = JournalEntry::withoutGlobalScopes()
            ->where('company_id', $supplier->company_id)->where('source_type', 'manual_reversal')->pluck('source_id');

        $lines = JournalEntryLine::query()
            ->where('account_id', $supplier->account_id)
            ->where('debit', '>', 0)
            ->whereHas('journalEntry', fn ($q) => $q->withoutGlobalScopes()
                ->where('company_id', $supplier->company_id)->where('source_type', 'manual')->whereNotIn('source_id', $reversed))
            ->with(['journalEntry' => fn ($q) => $q->withoutGlobalScopes()])
            ->get();

        $applied = BillJournalApplication::withoutGlobalScopes()
            ->whereIn('journal_entry_line_id', $lines->pluck('id'))
            ->selectRaw('journal_entry_line_id, SUM(amount) as total')->groupBy('journal_entry_line_id')
            ->pluck('total', 'journal_entry_line_id');

        return $lines
            ->map(function (JournalEntryLine $line) use ($applied) {
                $used = round((float) ($applied[$line->id] ?? 0), 2);

                return (object) [
                    'line' => $line, 'entry' => $line->journalEntry, 'applied' => $used,
                    'remaining' => round((float) $line->debit - $used, 2),
                ];
            })
            ->filter(fn ($row) => $row->remaining > 0.004)
            ->sortByDesc(fn ($row) => $row->entry->entry_date->timestamp * 1000000 + $row->line->id)
            ->values();
    }

    /** The supplier's ledger balance, debit positive: what the account holds in total, applied or not. */
    public function ledgerBalance(Supplier $supplier): float
    {
        if (! $supplier->account_id) {
            return 0.0;
        }

        return round((float) JournalEntryLine::where('account_id', $supplier->account_id)->sum('debit')
            - (float) JournalEntryLine::where('account_id', $supplier->account_id)->sum('credit'), 2);
    }

    /**
     * @param  array<int, float|string>  $amounts  journal line id => amount to use
     * @return array{count: int, total: float}
     *
     * @throws \DomainException with a message fit to show the user, when nothing was applied
     */
    public function apply(Bill $bill, array $amounts, ?int $userId): array
    {
        return DB::transaction(function () use ($bill, $amounts, $userId) {
            // Re-read the bill under a lock so two people applying at once cannot both fill the same balance.
            $bill = Bill::withoutGlobalScopes()->whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if ($bill->status !== 'posted') {
                throw new \DomainException(__('Only a posted bill can be settled with a supplier balance.'));
            }
            if ($bill->currency && $bill->currency !== $bill->company->currency) {
                throw new \DomainException(__('This bill is in :currency, so a journal debit in :base cannot be applied to it directly. Use Record payment on the bill instead, which takes the exchange rate it was paid at.', [
                    'currency' => $bill->currency, 'base' => $bill->company->currency,
                ]));
            }
            if ($bill->balanceDue() <= 0.004) {
                throw new \DomainException(__('This bill has nothing left to pay.'));
            }

            $available = $this->candidates($bill->supplier)->keyBy(fn ($row) => $row->line->id);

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
                throw new \DomainException(__('The selected journal debit(s) are no longer available — they may already be used by another bill, or the entry was reversed.'));
            }

            $total = round((float) $rows->sum('amount'), 2);
            if ($total > $bill->balanceDue() + 0.01) {
                throw new \DomainException(__('These amounts total :total, more than the :balance still due on this bill. Reduce one of the amounts and try again.', [
                    'total' => Money::format($total), 'balance' => Money::format($bill->balanceDue()),
                ]));
            }

            foreach ($rows as ['row' => $row, 'amount' => $use]) {
                $payment = $bill->billPayments()->create([
                    'amount' => $use,
                    'paid_at' => $row->entry->entry_date,
                    'method' => 'supplier_balance',
                    'reference' => $row->entry->entry_number,
                ]);

                BillJournalApplication::create([
                    'company_id' => $bill->company_id, 'bill_id' => $bill->id, 'bill_payment_id' => $payment->id,
                    'journal_entry_line_id' => $row->line->id, 'created_by' => $userId, 'amount' => $use,
                ]);
            }

            $bill->amount_paid = $bill->billPayments()->sum('amount');
            $bill->save();

            return ['count' => $rows->count(), 'total' => $total];
        });
    }
}
