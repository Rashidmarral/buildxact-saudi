<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\BillItem;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What an item has actually been bought for, so the buyer sees on a bill or
 * purchase order whether a price went up or another supplier was cheaper.
 */
class ItemPurchasePriceController extends Controller
{
    public function __invoke(Request $request, Item $item): JsonResponse
    {
        $supplierId = $request->integer('supplier_id') ?: null;

        $base = BillItem::query()
            ->join('bills', 'bills.id', '=', 'bill_items.bill_id')
            ->leftJoin('suppliers', 'suppliers.id', '=', 'bills.supplier_id')
            ->where('bills.company_id', $item->company_id)
            ->where('bill_items.item_id', $item->id)
            ->whereIn('bills.status', ['posted', 'paid', 'partial', 'overdue'])
            ->select('bill_items.unit_price', 'bills.bill_date', 'bills.bill_number', 'bills.supplier_id', 'suppliers.name as supplier_name');

        $fromSupplier = $supplierId
            ? (clone $base)->where('bills.supplier_id', $supplierId)->orderByDesc('bills.bill_date')->orderByDesc('bills.id')->limit(5)->get()
            : collect();

        $cheapest = (clone $base)
            ->where('bills.bill_date', '>=', now()->subYear()->toDateString())
            ->when($supplierId, fn ($q) => $q->where('bills.supplier_id', '!=', $supplierId))
            ->orderBy('bill_items.unit_price')->orderByDesc('bills.bill_date')->first();

        $row = fn ($r) => $r ? [
            'price' => round((float) $r->unit_price, 2), 'date' => \Illuminate\Support\Carbon::parse($r->bill_date)->toDateString(),
            'bill' => $r->bill_number, 'supplier' => $r->supplier_name,
        ] : null;

        $history = $fromSupplier->map($row)->values();

        return response()->json([
            'last' => $history->first(),
            'history' => $history,
            'cheapest_other' => $row($cheapest),
        ]);
    }
}
