<?php

namespace App\Services\Inventory;

use App\Models\CreditNote;
use App\Models\InventoryCostConsumption;
use App\Models\InventoryCostLayer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\ItemStock;
use RuntimeException;

/**
 * Optional "return goods to stock" on a sales credit note: the credited
 * quantities go back into the invoice's warehouse and the cost that was
 * expensed as cost of goods sold comes back out of it (Dr Inventory,
 * Cr COGS — posted by LedgerPostingService::postCreditNote()).
 */
class CreditNoteStockReturn
{
    /**
     * Stock movements this credit note implies, per item (kits expand to their components).
     *
     * @return array<int, array{item_id: int, base_qty: float, unit_cost: float}>
     */
    public function plan(CreditNote $creditNote, Invoice $invoice): array
    {
        $creditNote->loadMissing('items');
        $invoice->loadMissing('items.item.kitComponents.componentItem');
        $byItem = [];

        foreach ($creditNote->items as $creditLine) {
            $invoiceLine = $creditLine->invoice_item_id ? $invoice->items->firstWhere('id', $creditLine->invoice_item_id) : null;
            $item = $invoiceLine?->item;
            if (! $item) {
                continue; // a freeform line is not tied to any stock item
            }

            $base = $item->baseQuantityFor((float) $creditLine->quantity, $creditLine->unit_id ?? $invoiceLine->unit_id);

            if ($item->is_kit) {
                foreach ($item->kitComponents as $component) {
                    if ($component->componentItem?->track_inventory) {
                        $byItem[$component->component_item_id] = ($byItem[$component->component_item_id] ?? 0.0) + (float) $component->quantity * $base;
                    }
                }
            } elseif ($item->track_inventory) {
                $byItem[$item->id] = ($byItem[$item->id] ?? 0.0) + $base;
            }
        }

        $plan = [];
        foreach ($byItem as $itemId => $qty) {
            if ($qty > 0) {
                $plan[] = ['item_id' => $itemId, 'base_qty' => round($qty, 4), 'unit_cost' => $this->unitCost($invoice, $itemId)];
            }
        }

        return $plan;
    }

    /** Puts the goods back, records the cost on the credit note and returns it. */
    public function apply(CreditNote $creditNote, Invoice $invoice, array $plan): float
    {
        if (! $invoice->stock_deducted || ! $invoice->warehouse_id) {
            throw new RuntimeException(__('This invoice did not take stock out of a warehouse, so there is nothing to return to stock.'));
        }

        if (empty($plan)) {
            throw new RuntimeException(__('None of the credited lines are stock items from the invoice, so there is nothing to return to stock.'));
        }

        foreach ($plan as $row) {
            $already = $this->alreadyReturned($invoice, $row['item_id'], $creditNote->id);
            $sold = $this->soldBase($invoice, $row['item_id']);
            if ($already + $row['base_qty'] - $sold > 0.0005) {
                throw new RuntimeException(__('More of ":name" would be returned to stock than this invoice sold.', ['name' => Item::withoutGlobalScopes()->find($row['item_id'])?->name ?? $row['item_id']]));
            }
        }

        $cost = 0.0;
        foreach ($plan as $row) {
            ItemStock::firstOrCreate(['item_id' => $row['item_id'], 'warehouse_id' => $invoice->warehouse_id], ['quantity' => 0])
                ->increment('quantity', $row['base_qty']);
            $cost += $row['base_qty'] * $row['unit_cost'];

            if (FifoCosting::enabled($invoice->company)) {
                // Returned units re-enter FIFO as a fresh layer at the cost they left at.
                InventoryCostLayer::withoutGlobalScopes()->create([
                    'company_id' => $invoice->company_id, 'item_id' => $row['item_id'], 'credit_note_id' => $creditNote->id,
                    'received_at' => now()->toDateString(), 'unit_cost' => round($row['unit_cost'], 4),
                    'quantity_received' => $row['base_qty'], 'quantity_remaining' => $row['base_qty'],
                ]);
            }
        }

        $cost = round($cost, 2);
        $creditNote->forceFill(['stock_returned' => true, 'stock_return_cost' => $cost, 'stock_warehouse_id' => $invoice->warehouse_id])->save();

        return $cost;
    }

    /** Voiding the credit note takes the goods back out again. */
    public function reverse(CreditNote $creditNote): void
    {
        if (! $creditNote->stock_returned || ! $creditNote->stock_warehouse_id) {
            return;
        }

        $invoice = $creditNote->invoice()->withoutGlobalScopes()->first();
        foreach ($this->plan($creditNote, $invoice) as $row) {
            ItemStock::firstOrCreate(['item_id' => $row['item_id'], 'warehouse_id' => $creditNote->stock_warehouse_id], ['quantity' => 0])
                ->decrement('quantity', $row['base_qty']);
        }

        InventoryCostLayer::withoutGlobalScopes()->where('credit_note_id', $creditNote->id)->update(['quantity_remaining' => 0]);
    }

    private function unitCost(Invoice $invoice, int $itemId): float
    {
        if (FifoCosting::enabled($invoice->company)) {
            $rows = InventoryCostConsumption::withoutGlobalScopes()->where('invoice_id', $invoice->id)->where('item_id', $itemId)->get();
            $qty = (float) $rows->sum('quantity');
            if ($qty > 0) {
                return round($rows->sum(fn ($r) => (float) $r->quantity * (float) $r->unit_cost) / $qty, 4);
            }
        }

        return (float) (Item::withoutGlobalScopes()->find($itemId)?->purchase_price ?? 0);
    }

    private function soldBase(Invoice $invoice, int $itemId): float
    {
        $invoice->loadMissing('items.item.kitComponents');
        $total = 0.0;
        foreach ($invoice->items as $line) {
            if (! $line->item) {
                continue;
            }
            $base = $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id);
            if ($line->item->is_kit) {
                $c = $line->item->kitComponents->firstWhere('component_item_id', $itemId);
                $total += $c ? (float) $c->quantity * $base : 0;
            } elseif ($line->item_id === $itemId) {
                $total += $base;
            }
        }

        return $total;
    }

    private function alreadyReturned(Invoice $invoice, int $itemId, int $exceptCreditNoteId): float
    {
        $total = 0.0;
        $others = CreditNote::withoutGlobalScopes()->where('invoice_id', $invoice->id)->where('status', 'issued')
            ->where('stock_returned', true)->where('id', '!=', $exceptCreditNoteId)->get();

        foreach ($others as $cn) {
            foreach ($this->plan($cn, $invoice) as $row) {
                if ($row['item_id'] === $itemId) {
                    $total += $row['base_qty'];
                }
            }
        }

        return $total;
    }
}
