<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Salesperson;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * What each salesperson has earned, using the commission rate on their record.
 *
 * Two bases, because companies differ: "invoiced" pays on net sales (before VAT,
 * after discounts) issued in the period less credit notes issued in it; "collected"
 * pays only on cash received in the period, with each payment reduced to its net-of-VAT
 * share of the invoice. Draft, cancelled and pending-approval invoices and imported
 * history never count.
 */
class SalesCommissionController extends Controller
{
    private const EXCLUDED_STATUSES = ['draft', 'cancelled', 'pending_approval'];

    public function index(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'basis' => ['nullable', 'in:invoiced,collected'], 'salesperson_id' => ['nullable', 'integer'],
        ]);
        $from = Carbon::parse($data['from'] ?? now()->startOfMonth())->startOfDay();
        $to = Carbon::parse($data['to'] ?? now())->endOfDay();
        $basis = $data['basis'] ?? 'invoiced';

        $people = Salesperson::orderBy('name')->get()->keyBy('id');
        $rows = [];
        $add = function (?int $id, float $net, string $kind) use (&$rows, $people, $data) {
            if (! $id || ! $people->has($id) || (! empty($data['salesperson_id']) && (int) $data['salesperson_id'] !== $id)) {
                return;
            }
            $rows[$id] ??= ['person' => $people[$id], 'sales' => 0.0, 'credits' => 0.0, 'collected' => 0.0, 'count' => 0];
            $rows[$id][$kind] += $net;
            if ($kind === 'sales' || $kind === 'collected') {
                $rows[$id]['count']++;
            }
        };

        if ($basis === 'invoiced') {
            Invoice::whereNotNull('salesperson_id')->where('is_imported', false)
                ->whereNotIn('status', self::EXCLUDED_STATUSES)->whereBetween('issue_date', [$from, $to])->get()
                ->each(fn (Invoice $i) => $add($i->salesperson_id, $this->net($i), 'sales'));

            CreditNote::with('invoice:id,salesperson_id,is_imported')->where('status', 'issued')->whereBetween('issue_date', [$from, $to])->get()
                ->each(fn (CreditNote $c) => $c->invoice && ! $c->invoice->is_imported
                    ? $add($c->invoice->salesperson_id, round((float) $c->subtotal * ((float) $c->exchange_rate ?: 1.0), 2), 'credits') : null);
        } else {
            InvoicePayment::with('invoice')->whereHas('invoice')->whereBetween('paid_at', [$from, $to])->get()->each(function (InvoicePayment $p) use ($add) {
                $i = $p->invoice;
                if (! $i || $i->is_imported || ! $i->salesperson_id || in_array($i->status, self::EXCLUDED_STATUSES, true) || (float) $i->total <= 0) {
                    return;
                }
                $rate = (float) $i->exchange_rate ?: 1.0;
                $add($i->salesperson_id, round((float) $p->amount * ($this->net($i) / ((float) $i->total * $rate)) , 2), 'collected');
            });
        }

        foreach ($rows as &$r) {
            $r['base'] = round($r['sales'] - $r['credits'] + $r['collected'], 2);
            $r['commission'] = round($r['base'] * (float) $r['person']->commission_rate / 100, 2);
        }
        unset($r);
        uasort($rows, fn ($a, $b) => $b['commission'] <=> $a['commission']);

        return view('user.salespersons.commission', [
            'rows' => array_values($rows), 'from' => $from, 'to' => $to, 'basis' => $basis, 'people' => $people,
            'selected' => $data['salesperson_id'] ?? null,
            'totalBase' => round(array_sum(array_column($rows, 'base')), 2), 'totalCommission' => round(array_sum(array_column($rows, 'commission')), 2),
        ]);
    }

    /** Net sales of an invoice in base currency: after discount, before VAT. */
    private function net(Invoice $i): float
    {
        return round(((float) $i->subtotal - (float) $i->discount_total) * ((float) $i->exchange_rate ?: 1.0), 2);
    }
}
