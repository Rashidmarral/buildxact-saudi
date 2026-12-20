<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\InvoiceItem;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * What an item has actually been sold for, so whoever writes an invoice or
 * quotation sees the last price this customer paid. Prices are the net unit
 * price after any line discount, before VAT. Draft, cancelled, pending-approval
 * and imported invoices are not counted.
 */
class ItemSalesPriceController extends Controller
{
    public function __invoke(Request $request, Item $item): JsonResponse
    {
        $clientId = $request->integer('client_id') ?: null;

        $history = $clientId
            ? InvoiceItem::query()
                ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
                ->where('invoices.company_id', $item->company_id)
                ->where('invoices.client_id', $clientId)
                ->where('invoice_items.item_id', $item->id)
                ->whereNotIn('invoices.status', ['draft', 'cancelled', 'pending_approval'])
                ->where('invoices.is_imported', false)
                ->whereNull('invoices.deleted_at')
                ->orderByDesc('invoices.issue_date')->orderByDesc('invoices.id')
                ->limit(5)
                ->get(['invoice_items.unit_price', 'invoices.issue_date', 'invoices.invoice_number', 'invoices.currency'])
                ->map(fn ($r) => [
                    'price' => round((float) $r->unit_price, 2),
                    'date' => Carbon::parse($r->issue_date)->toDateString(),
                    'invoice' => $r->invoice_number,
                    'currency' => $r->currency,
                ])->values()
            : collect();

        return response()->json(['last' => $history->first(), 'history' => $history]);
    }
}
