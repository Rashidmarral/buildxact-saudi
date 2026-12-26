<?php

namespace App\Support;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Supplier;
use Illuminate\Support\Collection;

/**
 * The numbers behind the client and supplier overview pages and the
 * "Outstanding" column on their lists. Everything is converted to the
 * company's base currency with each document's own exchange rate, so a
 * foreign-currency invoice never blends raw numbers into the totals.
 */
class PartyOverview
{
    private const INVOICE_OPEN = ['sent', 'partially_paid'];

    /** @return array<string,mixed> */
    public static function forClient(Client $client): array
    {
        $invoices = Invoice::query()->where('client_id', $client->id)
            ->whereNotIn('status', ['draft', 'cancelled', 'pending_approval'])
            ->with('invoicePayments')->orderByDesc('issue_date')->orderByDesc('id')->get();

        $open = $invoices->filter(fn (Invoice $i) => in_array($i->status, self::INVOICE_OPEN, true) && $i->balanceDue() > 0.004);
        $overdue = $open->filter(fn (Invoice $i) => $i->isOverdue());

        $paidTimes = [];
        foreach ($invoices->where('issue_date', '>=', now()->subYear()->startOfDay()) as $invoice) {
            if ($invoice->balanceDue() <= 0.004 && $invoice->invoicePayments->isNotEmpty()) {
                $paidTimes[] = max(0, (int) $invoice->issue_date->startOfDay()->diffInDays($invoice->invoicePayments->max('paid_at')->startOfDay(), false));
            }
        }

        $lastPayment = $invoices->flatMap->invoicePayments->max('paid_at');

        return [
            'invoice_count' => $invoices->count(),
            'billed' => self::base($invoices, fn (Invoice $i) => (float) $i->total),
            'outstanding' => self::base($open, fn (Invoice $i) => $i->balanceDue()),
            'overdue' => self::base($overdue, fn (Invoice $i) => $i->balanceDue()),
            'overdue_count' => $overdue->count(),
            'oldest_overdue_days' => $overdue->isEmpty() ? null : $overdue->max(fn (Invoice $i) => $i->daysOverdue()),
            'last_invoice_date' => $invoices->first()?->issue_date,
            'last_payment_date' => $lastPayment,
            'avg_days_to_pay' => $paidTimes === [] ? null : round(array_sum($paidTimes) / count($paidTimes), 1),
            'credit_limit' => $client->credit_limit !== null && (float) $client->credit_limit > 0 ? (float) $client->credit_limit : null,
            'recent' => $invoices->take(10),
        ];
    }

    /** @return array<string,mixed> */
    public static function forSupplier(Supplier $supplier): array
    {
        $bills = Bill::query()->with('purchaseReturns', 'subcontractorDeductions')->where('supplier_id', $supplier->id)
            ->where('status', 'posted')->orderByDesc('bill_date')->orderByDesc('id')->get();

        $open = $bills->filter(fn (Bill $b) => $b->balanceDue() > 0.004);
        $overdue = $open->filter(fn (Bill $b) => $b->due_date && $b->due_date->startOfDay()->lt(now()->startOfDay()));

        return [
            'bill_count' => $bills->count(),
            'billed' => self::base($bills, fn (Bill $b) => (float) $b->total),
            'outstanding' => self::base($open, fn (Bill $b) => $b->balanceDue()),
            'overdue' => self::base($overdue, fn (Bill $b) => $b->balanceDue()),
            'overdue_count' => $overdue->count(),
            'last_bill_date' => $bills->first()?->bill_date,
            'recent' => $bills->take(10),
        ];
    }

    /** @return array<int,float> client id => what they owe, base currency */
    public static function clientOutstanding(Collection $clients): array
    {
        if ($clients->isEmpty()) {
            return [];
        }

        return Invoice::query()->whereIn('client_id', $clients->pluck('id'))
            ->whereIn('status', self::INVOICE_OPEN)->get()
            ->groupBy('client_id')
            ->map(fn (Collection $rows) => self::base($rows, fn (Invoice $i) => max(0.0, $i->balanceDue())))
            ->all();
    }

    /** @return array<int,float> supplier id => what we owe, base currency */
    public static function supplierOutstanding(Collection $suppliers): array
    {
        if ($suppliers->isEmpty()) {
            return [];
        }

        return Bill::query()->whereIn('supplier_id', $suppliers->pluck('id'))
            ->where('status', 'posted')->get()
            ->groupBy('supplier_id')
            ->map(fn (Collection $rows) => self::base($rows, fn (Bill $b) => max(0.0, $b->balanceDue())))
            ->all();
    }

    private static function base(Collection $documents, callable $amount): float
    {
        return round((float) $documents->sum(fn ($doc) => $amount($doc) * ((float) $doc->exchange_rate ?: 1.0)), 2);
    }
}
