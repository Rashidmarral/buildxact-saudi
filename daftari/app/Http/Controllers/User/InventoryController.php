<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Http\Controllers\User\Concerns\ResolvesReportPeriod;
use App\Models\Item;
use App\Models\ItemStock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class InventoryController extends Controller
{
    use ExportsCsv, ResolvesPerPage, ResolvesReportPeriod;

    public function stock(Request $request)
    {
        $stocks = ItemStock::with('item', 'warehouse')
            ->whereHas('item', fn ($q) => $q->where('track_inventory', true))
            ->orderBy(Item::select('name')->whereColumn('items.id', 'item_stocks.item_id'))
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();

        $svc = app(\App\Services\StockAvailability::class);
        $reserved = [];
        if ($svc->mode(\Auth::user()->company) !== 'off') {
            foreach ($stocks->pluck('item_id')->unique() as $itemId) {
                $reserved[$itemId] = $svc->reserved($itemId);
            }
        }

        return view('user.inventory.stock', compact('stocks', 'reserved'));
    }

    /**
     * Items whose stock has gone below zero in some warehouse — sold or
     * issued before the purchase was recorded, or a missing stock take. The
     * quantity needed to bring each back to zero is shown so a manager can
     * fix them with a stock adjustment or the missing bill.
     */
    public function negativeStock(Request $request)
    {
        $rows = ItemStock::with('item', 'warehouse')
            ->where('quantity', '<', 0)
            ->whereHas('item', fn ($q) => $q->where('track_inventory', true))
            ->get()
            ->sortBy(fn (ItemStock $s) => (float) $s->quantity)
            ->values()
            ->map(fn (ItemStock $s) => [
                'item' => $s->item,
                'warehouse' => $s->warehouse,
                'qty' => (float) $s->quantity,
                'value' => round((float) $s->quantity * (float) ($s->item->purchase_price ?? 0), 2),
            ]);

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('negative-stock-'.now()->format('Y-m-d').'.csv',
                [__('Item'), __('SKU'), __('Warehouse'), __('Quantity'), __('To bring back to zero'), __('Value at cost')],
                $rows->map(fn ($r) => [$r['item']->name, $r['item']->sku, $r['warehouse']?->name, $r['qty'], abs($r['qty']), $r['value']]));
        }

        return view('user.inventory.negative-stock', ['rows' => $rows, 'totalValue' => $rows->sum('value'), 'showCost' => Auth::user()->canViewCosts()]);
    }

    /**
     * Stock card: every movement of one item (optionally in one warehouse)
     * with a running balance. Movements are logged by ItemStock itself
     * (App\Services\Inventory\StockMovementRecorder), so history starts
     * the day that logging went live. Anything on hand before that appears
     * as an explicit "before tracking" line, so the balance still ties to
     * the stock-on-hand report instead of silently starting from zero.
     */
    public function stockCard(Request $request)
    {
        $items = Item::where('track_inventory', true)->orderBy('name')->get(['id', 'name', 'sku']);
        $warehouses = \App\Models\Warehouse::orderBy('name')->get(['id', 'name']);

        $item = $request->filled('item_id') ? $items->firstWhere('id', $request->integer('item_id')) : null;
        $warehouseId = $request->filled('warehouse_id') ? $warehouses->firstWhere('id', $request->integer('warehouse_id'))?->id : null;
        $from = $request->filled('from') ? \Carbon\Carbon::parse($request->query('from'))->startOfDay() : now()->subDays(90)->startOfDay();
        $to = $request->filled('to') ? \Carbon\Carbon::parse($request->query('to'))->endOfDay() : now()->endOfDay();

        $rows = collect();
        $opening = 0.0;
        $closing = 0.0;
        $trackedSince = null;

        if ($item) {
            $base = fn () => \App\Models\StockMovement::where('item_id', $item->id)
                ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId));

            $onHand = (float) ItemStock::where('item_id', $item->id)->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))->sum('quantity');
            $loggedTotal = (float) $base()->sum('quantity_delta');
            $untracked = round($onHand - $loggedTotal, 4);
            $trackedSince = $base()->min('created_at');

            $opening = round($untracked + (float) $base()->where('created_at', '<', $from)->sum('quantity_delta'), 4);

            $movements = $base()->with('warehouse', 'user')->whereBetween('created_at', [$from, $to])->orderBy('created_at')->orderBy('id')->get();
            $links = $this->stockMovementSources($movements);

            $balance = $opening;
            $rows = $movements->map(function ($m) use (&$balance, $links) {
                $balance = round($balance + (float) $m->quantity_delta, 4);
                $source = $links[$m->source_type.'#'.$m->source_id] ?? null;

                return [
                    'date' => $m->created_at,
                    'type' => \App\Services\Inventory\StockMovementRecorder::label($m->reason),
                    'reference' => $source['label'] ?? null,
                    'url' => $source['url'] ?? null,
                    'warehouse' => $m->warehouse?->name,
                    'user' => $m->user?->name,
                    'in' => $m->quantity_delta > 0 ? (float) $m->quantity_delta : 0.0,
                    'out' => $m->quantity_delta < 0 ? abs((float) $m->quantity_delta) : 0.0,
                    'balance' => $balance,
                ];
            });
            $closing = $balance;
        }

        if ($item && $request->query('export') === 'csv') {
            return $this->csvResponse('stock-card-'.$item->id.'-'.now()->format('Y-m-d').'.csv',
                [__('Date'), __('Type'), __('Reference'), __('Warehouse'), __('In'), __('Out'), __('Balance')],
                $rows->map(fn ($r) => [$r['date']->format('Y-m-d H:i'), __($r['type']), $r['reference'], $r['warehouse'], $r['in'] ?: '', $r['out'] ?: '', $r['balance']]));
        }

        return view('user.inventory.stock-card', [
            'items' => $items, 'warehouses' => $warehouses, 'item' => $item, 'warehouseId' => $warehouseId,
            'from' => $from, 'to' => $to, 'rows' => $rows, 'opening' => $opening, 'closing' => $closing,
            'trackedSince' => $trackedSince ? \Carbon\Carbon::parse($trackedSince) : null,
        ]);
    }

    /**
     * Document number + link for each movement that came from a bound
     * document. Only models we can name and link are resolved; the rest
     * show their type alone.
     *
     * @return array<string, array{label:string, url:?string}>
     */
    private function stockMovementSources($movements): array
    {
        $known = [
            \App\Models\Invoice::class => ['app.invoices.show', 'invoice_number'],
            \App\Models\Bill::class => ['app.bills.show', 'bill_number'],
            \App\Models\CreditNote::class => ['app.credit-notes.show', 'credit_note_number'],
            \App\Models\PurchaseReturn::class => ['app.purchase-returns.show', 'return_number'],
        ];

        $out = [];
        foreach ($movements->whereNotNull('source_type')->groupBy('source_type') as $type => $group) {
            if (! isset($known[$type])) {
                continue;
            }
            [$routeName, $numberColumn] = $known[$type];
            foreach ($type::whereIn('id', $group->pluck('source_id')->unique())->get() as $model) {
                $out[$type.'#'.$model->id] = [
                    'label' => (string) $model->{$numberColumn},
                    'url' => \Illuminate\Support\Facades\Route::has($routeName) ? route($routeName, $model) : null,
                ];
            }
        }

        return $out;
    }

    /**
     * Stock that hasn't sold for N days: cash sitting on a shelf. "Sold" =
     * on a non-draft, non-cancelled invoice line or a completed POS sale.
     * Items first created inside the window are left out (they haven't had
     * a fair chance to sell yet).
     */
    public function slowMoving(Request $request)
    {
        $days = in_array((int) $request->query('days'), [30, 60, 90, 180, 365], true) ? (int) $request->query('days') : 90;
        $cutoff = now()->subDays($days)->startOfDay();

        $onHand = ItemStock::query()->selectRaw('item_id, SUM(quantity) as qty')->groupBy('item_id')->pluck('qty', 'item_id');

        $invoiceLast = \DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.company_id', \Auth::user()->company_id)
            ->whereNotIn('invoices.status', \App\Models\Invoice::NOT_ISSUED_STATUSES)
            ->whereNull('invoices.deleted_at')
            ->whereNotNull('invoice_items.item_id')
            ->groupBy('invoice_items.item_id')
            ->selectRaw('invoice_items.item_id, MAX(invoices.issue_date) as last_sold')
            ->pluck('last_sold', 'item_id');

        $posLast = \DB::table('pos_sale_items')
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->where('pos_sales.company_id', \Auth::user()->company_id)
            ->where('pos_sales.status', 'completed')
            ->whereNotNull('pos_sale_items.item_id')
            ->groupBy('pos_sale_items.item_id')
            ->selectRaw('pos_sale_items.item_id, MAX(pos_sales.created_at) as last_sold')
            ->pluck('last_sold', 'item_id');

        $rows = Item::where('track_inventory', true)->whereIn('id', $onHand->filter(fn ($q) => (float) $q > 0)->keys())->get()
            ->map(function (Item $item) use ($onHand, $invoiceLast, $posLast, $cutoff) {
                $dates = array_filter([$invoiceLast[$item->id] ?? null, $posLast[$item->id] ?? null]);
                $last = $dates ? \Illuminate\Support\Carbon::parse(max($dates)) : null;
                $qty = (float) $onHand[$item->id];

                return ['item' => $item, 'qty' => $qty, 'value' => round($qty * (float) ($item->purchase_price ?? 0), 2), 'last_sold' => $last,
                    'days' => $last ? (int) $last->diffInDays(now()) : null, 'is_slow' => ($last === null || $last->lt($cutoff)) && $item->created_at->lt($cutoff)];
            })
            ->filter(fn ($r) => $r['is_slow'])
            ->sortByDesc('value')->values();

        return view('user.inventory.slow-moving', ['rows' => $rows, 'days' => $days, 'totalValue' => $rows->sum('value'), 'showCost' => Auth::user()->canViewCosts()]);
    }

    public function takeSnapshot(\App\Services\Inventory\InventorySnapshotService $snapshots)
    {
        $rows = $snapshots->take(\Illuminate\Support\Facades\Auth::user()->company);

        return redirect()->route('app.inventory.valuation', ['as_of' => now()->toDateString()])
            ->with('status', __('Stock snapshot saved for today (:n rows).', ['n' => $rows]));
    }

    public function valuation(Request $request, \App\Services\Inventory\InventorySnapshotService $snapshots)
    {
        abort_unless(Auth::user()->canViewCosts(), 403);

        if ($request->filled('as_of')) {
            return $this->valuationAsOf($request, $snapshots);
        }

        $company = Auth::user()->company;

        $stockRows = ItemStock::with('item', 'warehouse')
            ->whereHas('item', fn ($q) => $q->where('track_inventory', true))
            ->get();

        // Under FIFO an item's stock is worth what its unsold cost layers
        // cost, not its oldest layer's price times every unit. Worked out
        // once per item and applied to each warehouse's share of it.
        $unitCost = fn ($stock) => (float) ($stock->item->purchase_price ?? 0);
        if (\App\Services\Inventory\FifoCosting::enabled($company)) {
            $layersByItem = \App\Models\InventoryCostLayer::where('quantity_remaining', '>', 0)->get()->groupBy('item_id');
            $quantityByItem = $stockRows->groupBy('item_id')->map(fn ($g) => (float) $g->sum('quantity'));
            $unitCost = fn ($stock) => \App\Services\Inventory\FifoCosting::unitValue(
                $layersByItem->get($stock->item_id, collect()),
                (float) $quantityByItem->get($stock->item_id, 0),
                (float) ($stock->item->purchase_price ?? 0),
            );
        }

        $stocks = $stockRows
            ->sortBy(fn ($stock) => $stock->item->name)
            ->map(fn ($stock) => [
                'item' => $stock->item,
                'warehouse' => $stock->warehouse,
                'quantity' => (float) $stock->quantity,
                'avg_cost' => round($unitCost($stock), 4),
                'total_value' => round((float) $stock->quantity * $unitCost($stock), 2),
            ]);

        return view('user.inventory.valuation', [
            'rows' => $stocks,
            'grandTotal' => round((float) $stocks->sum('total_value'), 2),
            // What the books carry in the Inventory account today, so a
            // difference from the stock list is visible rather than silent.
            'glBalance' => $snapshots->glBalance($company, now()->startOfDay()),
            'fifo' => \App\Services\Inventory\FifoCosting::enabled($company),
        ]);
    }

    private function valuationAsOf(Request $request, \App\Services\Inventory\InventorySnapshotService $snapshots)
    {
        $request->validate(['as_of' => ['required', 'date', 'before_or_equal:today']]);

        $company = \Illuminate\Support\Facades\Auth::user()->company;
        $asOf = \Illuminate\Support\Carbon::parse($request->input('as_of'))->startOfDay();
        $snapshotDate = $snapshots->dateFor($company, $asOf);

        $rows = $snapshotDate
            ? \App\Models\InventorySnapshot::whereDate('snapshot_date', $snapshotDate->toDateString())->orderBy('item_name')->get()
            : collect();

        return view('user.inventory.valuation', [
            'asOf' => $asOf,
            'snapshotDate' => $snapshotDate,
            'snapRows' => $rows,
            'grandTotal' => (float) $rows->sum('value'),
            'glBalance' => $snapshots->glBalance($company, $asOf),
            'rows' => collect(),
        ]);
    }

    /**
     * Margin per item sold in the period: revenue from invoice lines
     * against each line's own frozen cost at the time it was created
     * (InvoiceController::syncItems()'s unit_cost snapshot — audit
     * finding INV-04) rather than the item's CURRENT purchase price. A
     * report for a past period must reflect what that sale actually cost
     * back then; recomputing from today's live cost silently shows a
     * different margin than the books actually recorded if the item's
     * cost has since changed. A line created before this snapshot
     * existed has no unit_cost on file and falls back to the item's
     * current price — a known approximation for pre-migration data only.
     */
    public function profitability(Request $request)
    {
        abort_unless(Auth::user()->canViewCosts(), 403);

        $period = $this->resolvePeriod($request);

        $rows = app(\App\Services\Reports\SalesMarginService::class)
            ->lines($period['from'], $period['to'])
            ->filter(fn (array $row) => $row['line']->item_id !== null && $row['line']->item !== null)
            ->groupBy(fn (array $row) => $row['line']->item_id)
            ->map(function ($lines) {
                $item = $lines->first()['line']->item;
                $revenue = (float) $lines->sum('revenue');
                $cost = (float) $lines->sum('cost');
                $margin = $revenue - $cost;

                return [
                    'item' => $item,
                    'quantity' => (float) $lines->sum('quantity'),
                    'revenue' => $revenue,
                    'cost' => $cost,
                    'margin' => $margin,
                    'margin_percent' => $revenue > 0.004 ? ($margin / $revenue) * 100 : 0.0,
                ];
            })
            ->sortByDesc('margin')
            ->values();

        // "By category" folds the item rows into one row per item category
        // (case-insensitive, blank = Uncategorised) using the same numbers.
        $groupBy = $request->query('group') === 'category' ? 'category' : 'item';
        if ($groupBy === 'category') {
            $rows = $rows->groupBy(fn (array $row) => mb_strtolower(trim((string) $row['item']->category)))
                ->map(function ($group) {
                    $revenue = (float) $group->sum('revenue');
                    $cost = (float) $group->sum('cost');
                    $name = trim((string) $group->first()['item']->category);

                    return [
                        'label' => $name === '' ? __('Uncategorised') : $name,
                        'quantity' => (float) $group->sum('quantity'),
                        'revenue' => $revenue,
                        'cost' => $cost,
                        'margin' => $revenue - $cost,
                        'margin_percent' => $revenue > 0.004 ? (($revenue - $cost) / $revenue) * 100 : 0.0,
                    ];
                })->sortByDesc('margin')->values();
        } else {
            $rows = $rows->map(fn (array $row) => $row + ['label' => $row['item']->name]);
        }

        $totals = [
            'revenue' => (float) $rows->sum('revenue'),
            'cost' => (float) $rows->sum('cost'),
            'margin' => (float) $rows->sum('margin'),
        ];

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('item-profitability.csv',
                [$groupBy === 'category' ? __('Category') : __('Item'), __('Qty sold'), __('Revenue'), __('Cost'), __('Margin'), __('Margin %')],
                $rows->map(fn (array $row) => [
                    $row['label'],
                    rtrim(rtrim(number_format($row['quantity'], 2, '.', ''), '0'), '.'),
                    number_format($row['revenue'], 2, '.', ''),
                    number_format($row['cost'], 2, '.', ''),
                    number_format($row['margin'], 2, '.', ''),
                    number_format($row['margin_percent'], 1, '.', ''),
                ]));
        }

        return view('user.inventory.profitability', [
            'rows' => $rows,
            'totals' => $totals,
            'period' => $period,
            'groupBy' => $groupBy,
        ]);
    }
}
