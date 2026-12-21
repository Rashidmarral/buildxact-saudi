<?php

namespace App\Services\Inventory;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Company;
use App\Models\InventoryCostConsumption;
use App\Models\InventoryCostLayer;
use App\Models\Invoice;
use App\Models\Item;

/**
 * First-in-first-out costing for invoiced goods. A posted bill that receives
 * stock opens a cost layer; issuing an invoice uses up the oldest layers first
 * and the cost of goods sold is what those layers cost. Stock that has no layer
 * (opening stock, adjustments, returns, stock from before FIFO was switched on)
 * is costed at the item's purchase price. The item's purchase price is kept at
 * the cost of the oldest layer still on hand, i.e. the next unit to be sold.
 */
class FifoCosting
{
    public static function enabled(?Company $company): bool
    {
        return $company?->inventory_costing_method === 'fifo';
    }

    public function receive(Bill $bill, BillItem $line, Item $item, float $baseQuantity): void
    {
        if ($baseQuantity <= 0) {
            return;
        }

        $cost = (float) $line->quantity * (float) $line->unit_price;

        InventoryCostLayer::withoutGlobalScopes()->create([
            'company_id' => $bill->company_id,
            'item_id' => $item->id,
            'bill_id' => $bill->id,
            'received_at' => $bill->bill_date?->toDateString() ?? now()->toDateString(),
            'unit_cost' => round($cost / $baseQuantity, 4),
            'quantity_received' => $baseQuantity,
            'quantity_remaining' => $baseQuantity,
        ]);

        $this->syncItemCost($item->id);
    }

    /** Voiding a bill takes its unsold units out of the layers; units already sold stay sold. */
    public function voidReceipt(Bill $bill): void
    {
        $layers = InventoryCostLayer::withoutGlobalScopes()->where('bill_id', $bill->id)->get();

        foreach ($layers as $layer) {
            $layer->update(['quantity_remaining' => 0]);
        }

        foreach ($layers->pluck('item_id')->unique() as $itemId) {
            $this->syncItemCost($itemId);
        }
    }

    /** Cost of goods sold for an invoice, using up the oldest layers. Safe to call twice. */
    public function consume(Invoice $invoice): float
    {
        $existing = InventoryCostConsumption::withoutGlobalScopes()->where('invoice_id', $invoice->id)->get();

        if ($existing->isNotEmpty()) {
            // Re-posting the same invoice: reuse what was recorded plus the
            // uncovered part, instead of using up the layers a second time.
            return round($this->totalFor($invoice, $existing), 2);
        }

        $invoice->loadMissing('items.item');
        $needs = [];
        foreach ($invoice->items->filter(fn ($l) => $l->item?->track_inventory) as $line) {
            $needs[$line->item_id] = ($needs[$line->item_id] ?? 0.0) + $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id);
        }

        $total = 0.0;
        foreach ($needs as $itemId => $needed) {
            $layers = InventoryCostLayer::withoutGlobalScopes()
                ->where('company_id', $invoice->company_id)->where('item_id', $itemId)->where('quantity_remaining', '>', 0)
                ->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();

            foreach ($layers as $layer) {
                if ($needed <= 0) {
                    break;
                }
                $take = min($needed, (float) $layer->quantity_remaining);
                $layer->update(['quantity_remaining' => round((float) $layer->quantity_remaining - $take, 4)]);
                InventoryCostConsumption::withoutGlobalScopes()->create([
                    'company_id' => $invoice->company_id, 'invoice_id' => $invoice->id, 'layer_id' => $layer->id,
                    'item_id' => $itemId, 'quantity' => $take, 'unit_cost' => $layer->unit_cost,
                ]);
                $total += $take * (float) $layer->unit_cost;
                $needed -= $take;
            }

            if ($needed > 0) {
                $total += $needed * (float) (Item::withoutGlobalScopes()->find($itemId)?->purchase_price ?? 0);
            }
            $this->syncItemCost($itemId);
        }

        return round($total, 2);
    }

    /**
     * Cost of units taken out of stock by something other than an invoice —
     * a POS sale or a stock write-down — using up the oldest layers first.
     * Safe to call twice for the same source. Units with no layer left are
     * costed at the item's purchase price, as invoices do.
     *
     * @param  array<int, float>  $needs  base quantity per item id
     */
    public function consumeUnits(int $companyId, string $sourceType, int $sourceId, array $needs): float
    {
        $existing = InventoryCostConsumption::withoutGlobalScopes()->where('source_type', $sourceType)->where('source_id', $sourceId)->get();

        $total = (float) $existing->sum(fn ($c) => (float) $c->quantity * (float) $c->unit_cost);

        foreach ($needs as $itemId => $needed) {
            if ($existing->isNotEmpty()) {
                $covered = (float) $existing->where('item_id', $itemId)->sum('quantity');
                if ($needed > $covered) {
                    $total += ($needed - $covered) * (float) (Item::withoutGlobalScopes()->find($itemId)?->purchase_price ?? 0);
                }

                continue;
            }

            $layers = InventoryCostLayer::withoutGlobalScopes()
                ->where('company_id', $companyId)->where('item_id', $itemId)->where('quantity_remaining', '>', 0)
                ->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();

            foreach ($layers as $layer) {
                if ($needed <= 0) {
                    break;
                }
                $take = min($needed, (float) $layer->quantity_remaining);
                $layer->update(['quantity_remaining' => round((float) $layer->quantity_remaining - $take, 4)]);
                InventoryCostConsumption::withoutGlobalScopes()->create([
                    'company_id' => $companyId, 'source_type' => $sourceType, 'source_id' => $sourceId, 'layer_id' => $layer->id,
                    'item_id' => $itemId, 'quantity' => $take, 'unit_cost' => $layer->unit_cost,
                ]);
                $total += $take * (float) $layer->unit_cost;
                $needed -= $take;
            }

            if ($needed > 0) {
                $total += $needed * (float) (Item::withoutGlobalScopes()->find($itemId)?->purchase_price ?? 0);
            }
            $this->syncItemCost($itemId);
        }

        return round($total, 2);
    }

    /** Voiding the POS sale or revoking the write-down gives its units back to the layers they came from. */
    public function restoreUnits(string $sourceType, int $sourceId): void
    {
        $consumptions = InventoryCostConsumption::withoutGlobalScopes()->where('source_type', $sourceType)->where('source_id', $sourceId)->get();

        foreach ($consumptions as $c) {
            InventoryCostLayer::withoutGlobalScopes()->where('id', $c->layer_id)->increment('quantity_remaining', $c->quantity);
        }

        InventoryCostConsumption::withoutGlobalScopes()->where('source_type', $sourceType)->where('source_id', $sourceId)->delete();

        foreach ($consumptions->pluck('item_id')->unique() as $itemId) {
            $this->syncItemCost($itemId);
        }
    }

    /** What one unit of an item cost when a POS sale took it out, or null when it used no layer. */
    public function unitCostOf(string $sourceType, int $sourceId, int $itemId): ?float
    {
        $rows = InventoryCostConsumption::withoutGlobalScopes()->where('source_type', $sourceType)->where('source_id', $sourceId)->where('item_id', $itemId)->get();
        $qty = (float) $rows->sum('quantity');

        return $qty > 0 ? round($rows->sum(fn ($r) => (float) $r->quantity * (float) $r->unit_cost) / $qty, 4) : null;
    }

    /** Cancelling an invoice gives its units back to the layers they came from. */
    public function restore(Invoice $invoice): void
    {
        $consumptions = InventoryCostConsumption::withoutGlobalScopes()->where('invoice_id', $invoice->id)->get();

        foreach ($consumptions as $c) {
            InventoryCostLayer::withoutGlobalScopes()->where('id', $c->layer_id)->increment('quantity_remaining', $c->quantity);
        }

        InventoryCostConsumption::withoutGlobalScopes()->where('invoice_id', $invoice->id)->delete();

        foreach ($consumptions->pluck('item_id')->unique() as $itemId) {
            $this->syncItemCost($itemId);
        }
    }

    private function totalFor(Invoice $invoice, $consumptions): float
    {
        $total = $consumptions->sum(fn ($c) => (float) $c->quantity * (float) $c->unit_cost);

        $invoice->loadMissing('items.item');
        $needs = [];
        foreach ($invoice->items->filter(fn ($l) => $l->item?->track_inventory) as $line) {
            $needs[$line->item_id] = ($needs[$line->item_id] ?? 0.0) + $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id);
        }

        foreach ($needs as $itemId => $needed) {
            $covered = (float) $consumptions->where('item_id', $itemId)->sum('quantity');
            if ($needed > $covered) {
                $total += ($needed - $covered) * (float) (Item::withoutGlobalScopes()->find($itemId)?->purchase_price ?? 0);
            }
        }

        return $total;
    }

    /**
     * What the stock on hand of an item is worth under FIFO: the cost of the
     * layers still unsold, plus any stock with no layer (opening stock,
     * adjustments, returns) at the item's purchase price. Per unit, so the
     * same figure serves every warehouse holding the item.
     *
     * @param  \Illuminate\Support\Collection<int, InventoryCostLayer>  $layers  this item's layers with units remaining
     */
    public static function unitValue(\Illuminate\Support\Collection $layers, float $totalQuantity, float $purchasePrice): float
    {
        if ($totalQuantity <= 0) {
            return $purchasePrice;
        }

        $layerQuantity = (float) $layers->sum('quantity_remaining');
        $layerValue = (float) $layers->sum(fn ($l) => (float) $l->quantity_remaining * (float) $l->unit_cost);

        if ($layerQuantity <= 0) {
            return $purchasePrice;
        }

        // More units in the layers than on the shelf (stock was written down
        // without selling): spread what the layers are worth over what is left.
        if ($layerQuantity >= $totalQuantity) {
            return $layerValue / $layerQuantity;
        }

        return ($layerValue + ($totalQuantity - $layerQuantity) * $purchasePrice) / $totalQuantity;
    }

    private function syncItemCost(int $itemId): void
    {
        $oldest = InventoryCostLayer::withoutGlobalScopes()->where('item_id', $itemId)->where('quantity_remaining', '>', 0)
            ->orderBy('received_at')->orderBy('id')->first();

        if ($oldest) {
            Item::withoutGlobalScopes()->where('id', $itemId)->update(['purchase_price' => round((float) $oldest->unit_cost, 2)]);
        }
    }
}
