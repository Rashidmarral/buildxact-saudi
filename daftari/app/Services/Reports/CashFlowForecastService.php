<?php

namespace App\Services\Reports;

use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\RecurringBill;
use App\Models\RecurringExpense;
use App\Models\RecurringInvoice;
use Illuminate\Support\Carbon;

/**
 * Week-by-week cash projection: today's bank/cash balances, plus what is
 * already owed to and by the business (open invoices and posted bills on
 * their due dates), plus the next runs of every active recurring invoice,
 * bill and expense. Anything already overdue is assumed settled in the
 * first week. Payroll and tax payments are not predicted.
 */
class CashFlowForecastService
{
    public function forecast(Company $company, int $weeks = 13): array
    {
        $weeks = max(1, min(26, $weeks));
        $today = now()->startOfDay();
        $end = $today->copy()->addWeeks($weeks)->subDay();

        $opening = round((float) BankAccount::where('is_active', true)->get()->sum(fn (BankAccount $b) => $b->currentBalance()), 2);

        $buckets = [];
        for ($i = 0; $i < $weeks; $i++) {
            $from = $today->copy()->addWeeks($i);
            $buckets[] = ['from' => $from, 'to' => $from->copy()->addDays(6), 'inflow' => 0.0, 'outflow' => 0.0, 'items' => ['in' => [], 'out' => []]];
        }

        $place = function (Carbon $date, float $amount, string $direction, string $label) use (&$buckets, $today, $end) {
            if ($date->gt($end) || $amount <= 0) {
                return;
            }

            $index = $date->lt($today) ? 0 : (int) floor($today->diffInDays($date) / 7);
            $buckets[$index][$direction === 'in' ? 'inflow' : 'outflow'] += $amount;
            $buckets[$index]['items'][$direction][] = ['label' => $label, 'amount' => round($amount, 2), 'date' => $date->copy()];
        };

        foreach (Invoice::whereIn('status', ['sent', 'partially_paid'])->where('type', '!=', 'draft')->with('client')->get() as $invoice) {
            if ($invoice->balanceDue() > 0.004) {
                $date = Carbon::instance($invoice->due_date ?? $invoice->issue_date);
                $place($date, $invoice->balanceDue() * ((float) $invoice->exchange_rate ?: 1), 'in', __('Invoice :number — :client', ['number' => $invoice->invoice_number, 'client' => $invoice->displayClientName()]));
            }
        }

        foreach (Bill::where('status', 'posted')->with('supplier')->get() as $bill) {
            if ($bill->balanceDue() > 0.004) {
                $date = Carbon::instance($bill->due_date ?? $bill->bill_date);
                $place($date, $bill->balanceDue() * ((float) $bill->exchange_rate ?: 1), 'out', __('Bill :number — :supplier', ['number' => $bill->bill_number, 'supplier' => $bill->supplier?->name]));
            }
        }

        foreach (RecurringInvoice::where('status', 'active')->with('items')->get() as $r) {
            $amount = $r->items->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_price * (1 + (float) $i->vat_rate / 100));
            $this->occurrences($r, $end, fn (Carbon $d) => $place($d->copy()->addDays((int) $r->due_days), $amount, 'in', __('Recurring invoice — :title', ['title' => $r->title])));
        }

        foreach (RecurringBill::where('status', 'active')->get() as $r) {
            $amount = collect($r->items)->sum(fn ($i) => (float) $i['quantity'] * (float) $i['unit_price'] * (1 + (float) ($i['vat_rate'] ?? 0) / 100));
            $this->occurrences($r, $end, fn (Carbon $d) => $place($d->copy()->addDays((int) $r->due_days), $amount, 'out', __('Recurring bill — :title', ['title' => $r->title])));
        }

        foreach (RecurringExpense::where('status', 'active')->get() as $r) {
            $this->occurrences($r, $end, fn (Carbon $d) => $place($d, (float) $r->gross_amount, 'out', __('Recurring expense — :title', ['title' => $r->title])));
        }

        $balance = $opening;
        $lowest = ['balance' => $opening, 'week' => null];
        $firstNegative = null;

        foreach ($buckets as $i => &$b) {
            $b['inflow'] = round($b['inflow'], 2);
            $b['outflow'] = round($b['outflow'], 2);
            $b['net'] = round($b['inflow'] - $b['outflow'], 2);
            $balance = round($balance + $b['net'], 2);
            $b['closing'] = $balance;

            if ($balance < $lowest['balance']) {
                $lowest = ['balance' => $balance, 'week' => $i];
            }
            if ($balance < 0 && $firstNegative === null) {
                $firstNegative = $i;
            }
        }
        unset($b);

        return ['opening' => $opening, 'weeks' => $buckets, 'lowest' => $lowest, 'firstNegative' => $firstNegative, 'closing' => $balance];
    }

    /** Calls $each for every run date of a recurring record that lands in [today, $end]. */
    private function occurrences($recurring, Carbon $end, \Closure $each): void
    {
        $date = Carbon::instance($recurring->next_run_date);
        $guard = 0;

        while ($date->lte($end) && $guard++ < 400) {
            if ($recurring->end_date && $date->gt($recurring->end_date)) {
                break;
            }

            $each($date->copy());
            $date = $recurring->nextRunDateAfter($date);
        }
    }
}
