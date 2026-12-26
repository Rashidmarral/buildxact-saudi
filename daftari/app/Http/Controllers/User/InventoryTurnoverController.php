<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemStock;
use App\Services\Reports\SalesMarginService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Stock cover and turnover per stock-tracked item, in units (no costs involved):
 * days of cover = on hand ÷ average units sold per day, and turns per year =
 * annualised units sold ÷ on hand. "On hand" is today's stock (all warehouses)
 * used as a stand-in for average stock, so treat turnover as an indicator.
 * Units sold come from invoices (draft, cancelled, pending-approval and imported
 * ones left out) plus completed POS sales, converted to the item's base unit.
 * Returns and credit notes are not deducted.
 */
class InventoryTurnoverController extends Controller
{
    use ExportsCsv;

    public const LOW_DAYS = 30;

    public const OVER_DAYS = 180;

    public function index(Request $request)
    {
        $data = $request->validate(['months' => ['nullable', 'in:3,6,12'], 'status' => ['nullable', 'in:low,healthy,over,none']]);
        $months = (int) ($data['months'] ?? 6);
        $days = max(1, (int) round($months * 30.4375));
        $from = now()->subMonths($months)->startOfDay();

        $sold = $this->unitsSold($from);
        $onHand = ItemStock::query()->selectRaw('item_id, SUM(quantity) as qty')->groupBy('item_id')->pluck('qty', 'item_id');

        $rows = Item::where('track_inventory', true)->orderBy('name')->get()->map(function (Item $item) use ($sold, $onHand, $days) {
            $units = round((float) ($sold[$item->id] ?? 0), 4);
            $stock = round((float) ($onHand[$item->id] ?? 0), 4);
            $perDay = $units / $days;
            $cover = $perDay > 0 ? round(max(0, $stock) / $perDay, 1) : null;
            $turns = $stock > 0 ? round($units * (365 / $days) / $stock, 2) : null;

            $status = match (true) {
                $units <= 0 => 'none',
                $cover < self::LOW_DAYS => 'low',
                $cover > self::OVER_DAYS => 'over',
                default => 'healthy',
            };

            return ['item' => $item, 'sold' => $units, 'on_hand' => $stock, 'per_day' => round($perDay, 3), 'cover' => $cover, 'turns' => $turns, 'status' => $status];
        });

        $counts = collect(['low', 'healthy', 'over', 'none'])->mapWithKeys(fn ($s) => [$s => $rows->where('status', $s)->count()]);

        if (! empty($data['status'])) {
            $rows = $rows->where('status', $data['status']);
        }
        // Tightest cover first; items with no sales go last.
        $rows = $rows->sortBy(fn (array $r) => $r['cover'] ?? PHP_INT_MAX)->values();

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('inventory-turnover.csv',
                [__('Item'), __('SKU'), __('Units sold'), __('On hand'), __('Avg per day'), __('Days of cover'), __('Turns per year'), __('Status')],
                $rows->map(fn ($r) => [$r['item']->name, $r['item']->sku, $r['sold'], $r['on_hand'], $r['per_day'], $r['cover'] ?? '', $r['turns'] ?? '', $r['status']]));
        }

        return view('user.inventory.turnover', compact('rows', 'counts', 'months') + ['status' => $data['status'] ?? null]);
    }

    /** @return array<int, float> item id => units sold since $from, in the item's base unit */
    private function unitsSold($from): array
    {
        $sold = [];

        InvoiceItem::with('item.itemUnits')
            ->whereNotNull('item_id')
            ->whereHas('invoice', fn ($q) => $q->where('is_imported', false)
                ->whereNotIn('status', SalesMarginService::EXCLUDED)
                ->where('issue_date', '>=', $from))
            ->get()
            ->each(function (InvoiceItem $line) use (&$sold) {
                if ($line->item) {
                    $sold[$line->item_id] = ($sold[$line->item_id] ?? 0) + $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id);
                }
            });

        DB::table('pos_sale_items')
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.company_id', Auth::user()->company_id)
            ->where('pos_sales.status', 'completed')
            ->whereNotNull('pos_sale_items.item_id')
            ->where('pos_sales.created_at', '>=', $from)
            ->selectRaw('pos_sale_items.item_id as item_id, SUM(pos_sale_items.quantity) as qty')
            ->groupBy('pos_sale_items.item_id')
            ->get()->each(function ($r) use (&$sold) {
                $sold[$r->item_id] = ($sold[$r->item_id] ?? 0) + (float) $r->qty;
            });

        return $sold;
    }
}
