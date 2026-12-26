<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use Illuminate\Http\Request;

/**
 * How reliably each supplier delivers, from purchase order expected dates and the
 * goods receipts recorded against them (so it needs the goods-receipt setting to
 * have been on). An order counts once it has at least one non-void receipt and an
 * expected date. "On time" means the first delivery arrived on or before that date;
 * "in full" means every line has been received in at least the ordered quantity.
 */
class SupplierDeliveryPerformanceController extends Controller
{
    public const WINDOWS = [3, 6, 12, 24];

    public function __invoke(Request $request)
    {
        $months = in_array((int) $request->query('months'), self::WINDOWS, true) ? (int) $request->query('months') : 12;
        $since = now()->subMonths($months)->startOfDay();

        $orders = PurchaseOrder::with(['supplier', 'items'])
            ->whereNotNull('expected_date')->whereNotIn('status', ['draft', 'void', 'rejected'])
            ->whereDate('order_date', '>=', $since)->whereHas('supplier')
            ->get();

        $receipts = GoodsReceipt::with('items')->whereIn('purchase_order_id', $orders->pluck('id'))->where('status', '!=', 'void')
            ->get()->groupBy('purchase_order_id');

        $stats = [];
        foreach ($orders as $po) {
            $r = $receipts->get($po->id);
            if (! $r || $r->isEmpty()) {
                continue;
            }

            $first = $r->min('received_date');
            $received = $r->flatMap->items->groupBy('purchase_order_item_id')->map(fn ($g) => (float) $g->sum('quantity'));
            $inFull = $po->items->isNotEmpty() && $po->items->every(fn ($i) => ($received[$i->id] ?? 0) + 0.0001 >= (float) $i->quantity);
            $daysLate = max(0, (int) $po->expected_date->startOfDay()->diffInDays($first->copy()->startOfDay(), false));

            $s = &$stats[$po->supplier_id];
            $s ??= ['supplier' => $po->supplier, 'orders' => 0, 'on_time' => 0, 'in_full' => 0, 'late_days' => 0, 'late' => 0, 'value' => 0.0];
            $s['orders']++;
            $s['value'] += (float) $po->total;
            $s['in_full'] += $inFull ? 1 : 0;
            if ($daysLate > 0) {
                $s['late']++;
                $s['late_days'] += $daysLate;
            } else {
                $s['on_time']++;
            }
            unset($s);
        }

        $rows = collect($stats)->map(fn (array $s) => $s + [
            'on_time_pct' => (int) round($s['on_time'] / $s['orders'] * 100),
            'in_full_pct' => (int) round($s['in_full'] / $s['orders'] * 100),
            'avg_days_late' => $s['late'] ? round($s['late_days'] / $s['late'], 1) : null,
        ])->sortBy([['on_time_pct', 'asc'], ['orders', 'desc']])->values();

        $orderTotal = $rows->sum('orders');

        return view('user.reports.supplier-delivery-performance', [
            'rows' => $rows, 'months' => $months, 'windows' => self::WINDOWS,
            'overallOnTime' => $orderTotal ? (int) round($rows->sum('on_time') / $orderTotal * 100) : null,
            'overallInFull' => $orderTotal ? (int) round($rows->sum('in_full') / $orderTotal * 100) : null,
            'orderTotal' => $orderTotal,
        ]);
    }
}
