<?php

namespace App\Services\Reports;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Tag;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Invoice lines priced for margin reporting, on the same basis as the sales
 * analysis so the two reports agree for the same period.
 *
 * Revenue per line = quantity × net unit price, less its share of the
 * invoice-level discount, converted to the company currency at the invoice's own
 * rate. Cost = quantity × the unit cost frozen on the line when it was sold
 * (falling back to the item's current purchase price), already in company
 * currency. Draft, cancelled and pending-approval invoices and imported history
 * never count.
 */
class SalesMarginService
{
    public const EXCLUDED = ['draft', 'cancelled', 'pending_approval'];

    /**
     * @return Collection<int, array{invoice: Invoice, line: InvoiceItem, quantity: float, revenue: float, cost: float}>
     */
    public function lines(CarbonInterface $from, CarbonInterface $to, ?int $tagId = null, bool $withItems = true): Collection
    {
        $invoices = Invoice::with(['client:id,name,name_ar', 'salesperson:id,name', 'items'.($withItems ? '.item' : '')])
            ->where('is_imported', false)
            ->whereNotIn('status', self::EXCLUDED)
            ->whereBetween('issue_date', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->when($tagId, fn ($q) => $q->whereIn('client_id', Tag::recordIds($tagId, 'client')))
            ->get();

        $out = collect();
        foreach ($invoices as $invoice) {
            $rate = (float) $invoice->exchange_rate ?: 1.0;
            $subtotal = (float) $invoice->subtotal;
            $keep = $subtotal > 0 ? 1 - ((float) $invoice->discount_total / $subtotal) : 1.0;

            foreach ($invoice->items as $line) {
                $quantity = (float) $line->quantity;
                $unitCost = $line->unit_cost !== null
                    ? (float) $line->unit_cost
                    : (float) ($line->item?->purchase_price ?? 0);

                $out->push([
                    'invoice' => $invoice,
                    'line' => $line,
                    'quantity' => $quantity,
                    'revenue' => round($quantity * (float) $line->unit_price * $keep * $rate, 2),
                    'cost' => round($quantity * $unitCost, 2),
                ]);
            }
        }

        return $out;
    }
}
