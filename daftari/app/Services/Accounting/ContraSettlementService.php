<?php

namespace App\Services\Accounting;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\ContraSettlement;
use App\Models\Invoice;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Offsets what a client owes against what we owe the same party as a supplier.
 * Only plain documents qualify: base currency (no FX), and for invoices no
 * retention (its receivable is split across two accounts), so the single
 * Dr payable / Cr receivable entry always lines up with the documents it settles.
 */
class ContraSettlementService
{
    public function __construct(private LedgerPostingService $ledger) {}

    /** @return \Illuminate\Support\Collection<int, Invoice> oldest due first */
    public function openInvoices(Company $company, Client $client)
    {
        return Invoice::where('client_id', $client->id)
            ->whereIn('status', ['sent', 'partially_paid'])
            ->where('currency', $company->currency)
            ->where(fn ($q) => $q->whereNull('retention_rate')->orWhere('retention_rate', 0))
            ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('id')
            ->get()
            ->filter(fn (Invoice $i) => $i->balanceDue() > 0.004)
            ->values();
    }

    /** @return \Illuminate\Support\Collection<int, Bill> oldest due first */
    public function openBills(Company $company, Supplier $supplier)
    {
        return Bill::where('supplier_id', $supplier->id)
            ->where('status', 'posted')
            ->where('currency', $company->currency)
            ->orderByRaw('due_date IS NULL')->orderBy('due_date')->orderBy('id')
            ->get()
            ->filter(fn (Bill $b) => $b->balanceDue() > 0.004)
            ->values();
    }

    public function settle(Company $company, Client $client, Supplier $supplier, float $amount, string $date, ?string $notes, ?int $userId): ContraSettlement
    {
        $amount = round($amount, 2);
        $invoices = $this->openInvoices($company, $client);
        $bills = $this->openBills($company, $supplier);
        $receivable = round($invoices->sum(fn (Invoice $i) => $i->balanceDue()), 2);
        $payable = round($bills->sum(fn (Bill $b) => $b->balanceDue()), 2);

        if ($amount <= 0 || $amount > min($receivable, $payable) + 0.004) {
            throw ValidationException::withMessages(['amount' => __('The amount must be between 0.01 and :max — the smaller of what the customer owes (:ar) and what you owe the supplier (:ap).', [
                'max' => number_format(min($receivable, $payable), 2), 'ar' => number_format($receivable, 2), 'ap' => number_format($payable, 2),
            ])]);
        }

        return DB::transaction(function () use ($company, $client, $supplier, $amount, $date, $notes, $userId, $invoices, $bills) {
            $settlement = ContraSettlement::create([
                'company_id' => $company->id, 'client_id' => $client->id, 'supplier_id' => $supplier->id,
                'amount' => $amount, 'date' => $date, 'notes' => $notes, 'status' => 'issued', 'created_by' => $userId,
            ]);

            $remaining = $amount;
            foreach ($invoices as $invoice) {
                if ($remaining <= 0.004) {
                    break;
                }
                $part = round(min($invoice->balanceDue(), $remaining), 2);
                $payment = $invoice->invoicePayments()->create(['amount' => $part, 'paid_at' => $date, 'method' => 'contra', 'reference' => $settlement->reference()]);
                $this->refreshInvoice($invoice);
                $settlement->allocations()->create(['invoice_payment_id' => $payment->id, 'amount' => $part]);
                $remaining = round($remaining - $part, 2);
            }

            $remaining = $amount;
            foreach ($bills as $bill) {
                if ($remaining <= 0.004) {
                    break;
                }
                $part = round(min($bill->balanceDue(), $remaining), 2);
                $payment = $bill->billPayments()->create(['amount' => $part, 'paid_at' => $date, 'method' => 'contra', 'reference' => $settlement->reference()]);
                $bill->amount_paid = $bill->billPayments()->sum('amount');
                $bill->save();
                $settlement->allocations()->create(['bill_payment_id' => $payment->id, 'amount' => $part]);
                $remaining = round($remaining - $part, 2);
            }

            $this->ledger->postContraSettlement($settlement->fresh(['client', 'supplier']));

            return $settlement;
        });
    }

    public function void(ContraSettlement $settlement): void
    {
        DB::transaction(function () use ($settlement) {
            $this->ledger->reverse($settlement->company, 'contra_settlement', $settlement->id, __('Contra settlement :ref voided', ['ref' => $settlement->reference()]));

            foreach ($settlement->allocations()->with('invoicePayment.invoice', 'billPayment.bill')->get() as $allocation) {
                if ($allocation->invoicePayment) {
                    $invoice = $allocation->invoicePayment->invoice;
                    $allocation->invoicePayment->delete();
                    $this->refreshInvoice($invoice);
                }

                if ($allocation->billPayment) {
                    $bill = $allocation->billPayment->bill;
                    $allocation->billPayment->delete();
                    $bill->amount_paid = $bill->billPayments()->sum('amount');
                    $bill->save();
                }
            }

            $settlement->update(['status' => 'void']);
        });
    }

    private function refreshInvoice(Invoice $invoice): void
    {
        $invoice->amount_paid = $invoice->invoicePayments()->sum('amount');
        $invoice->status = $invoice->isFullyPaid() ? 'paid' : ((float) $invoice->amount_paid > 0 ? 'partially_paid' : 'sent');
        $invoice->save();
    }
}
