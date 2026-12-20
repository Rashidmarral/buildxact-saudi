<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Models\Item;
use App\Models\ItemStock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * ABC classification: items ranked by value, then split so that the first items
 * making up 80% of the total are class A, the next 15% class B, and the long
 * tail (the last 5%) class C. Value is either net sales over a period (after line and overall invoice discounts) or the
 * stock value held today.
 */
class InventoryAbcController extends Controller
{
    use ExportsCsv;

    public const A_LIMIT = 80.0;

    public const B_LIMIT = 95.0;

    public function index(Request $request)
    {
        $data = $request->validate([
            'basis' => ['nullable', 'in:sales,stock'],
            'months' => ['nullable', 'in:3,6,12,24'],
        ]);
        $basis = $data['basis'] ?? 'sales';
        // Stock value is quantity x purchase price, so it needs cost access.
        abort_if($basis === 'stock' && ! Auth::user()->canViewCosts(), 403);
        $months = (int) ($data['months'] ?? 12);

        $values = $basis === 'sales' ? $this->salesValues($months) : $this->stockValues();

        $items = Item::where('track_inventory', true)->orderBy('name')->get();
        $total = round(array_sum($values), 2);

        $rows = $items->map(fn (Item $item) => ['item' => $item, 'value' => round((float) ($values[$item->id] ?? 0), 2)])
            ->sortByDesc('value')->values();

        $cum = 0.0;
        $rows = $rows->map(function (array $r) use (&$cum, $total) {
            $before = $total > 0 ? $cum / $total * 100 : 100;
            $cum += max(0, $r['value']);
            $r['share'] = $total > 0 ? round($r['value'] / $total * 100, 2) : 0.0;
            $r['cumulative'] = $total > 0 ? round($cum / $total * 100, 2) : 0.0;
            $r['class'] = $r['value'] <= 0 || $before >= self::B_LIMIT ? 'C' : ($before < self::A_LIMIT ? 'A' : 'B');

            return $r;
        });

        $summary = collect(['A', 'B', 'C'])->mapWithKeys(fn ($c) => [$c => [
            'items' => $rows->where('class', $c)->count(),
            'value' => round($rows->where('class', $c)->sum('value'), 2),
            'share' => $total > 0 ? round($rows->where('class', $c)->sum('value') / $total * 100, 1) : 0.0,
        ]]);

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('inventory-abc-'.$basis.'.csv',
                [__('Class'), __('Item'), __('SKU'), __('Value'), __('Share %'), __('Cumulative %')],
                $rows->map(fn ($r) => [$r['class'], $r['item']->name, $r['item']->sku, number_format($r['value'], 2, '.', ''), $r['share'], $r['cumulative']]));
        }

        return view('user.inventory.abc', compact('rows', 'summary', 'basis', 'months', 'total'));
    }

    /** @return array<int, float> item id => net sales value in base currency over the last N months */
    private function salesValues(int $months): array
    {
        $companyId = Auth::user()->company_id;
        $from = now()->subMonths($months)->startOfDay();
        $values = [];

        DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.company_id', $companyId)
            ->whereNotIn('invoices.status', ['draft', 'cancelled', 'pending_approval'])
            ->whereNull('invoices.deleted_at')
            ->where('invoices.is_imported', false)
            ->whereNotNull('invoice_items.item_id')
            ->whereDate('invoices.issue_date', '>=', $from)
            ->selectRaw('invoice_items.item_id as item_id, SUM(invoice_items.quantity * invoice_items.unit_price * COALESCE(NULLIF(invoices.exchange_rate, 0), 1) * CASE WHEN invoices.subtotal > 0 THEN 1 - COALESCE(invoices.discount_total, 0) * 1.0 / invoices.subtotal ELSE 1 END) as value')
            ->groupBy('invoice_items.item_id')
            ->get()->each(function ($r) use (&$values) {
                $values[$r->item_id] = ($values[$r->item_id] ?? 0) + (float) $r->value;
            });

        DB::table('pos_sale_items')
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.company_id', $companyId)
            ->where('pos_sales.status', 'completed')
            ->whereNotNull('pos_sale_items.item_id')
            ->where('pos_sales.created_at', '>=', $from)
            ->selectRaw('pos_sale_items.item_id as item_id, SUM(pos_sale_items.quantity * pos_sale_items.unit_price - pos_sale_items.discount_amount) as value')
            ->groupBy('pos_sale_items.item_id')
            ->get()->each(function ($r) use (&$values) {
                $values[$r->item_id] = ($values[$r->item_id] ?? 0) + (float) $r->value;
            });

        return $values;
    }

    /** @return array<int, float> item id => quantity on hand x purchase price */
    private function stockValues(): array
    {
        $qty = ItemStock::query()->selectRaw('item_id, SUM(quantity) as qty')->groupBy('item_id')->pluck('qty', 'item_id');

        return Item::where('track_inventory', true)->get()
            ->mapWithKeys(fn (Item $i) => [$i->id => max(0, (float) ($qty[$i->id] ?? 0)) * (float) ($i->purchase_price ?? 0)])->all();
    }
}
