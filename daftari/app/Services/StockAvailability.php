<?php

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\SalesOrderItem;

/**
 * Overselling control, driven by Company::$stock_control:
 *   off   – nothing is checked (the default; stock may go negative)
 *   warn  – the sale goes through, the user is told which items are short
 *   block – the sale is refused
 *
 * "Available" = quantity on hand in the selling warehouse minus what other
 * confirmed, not-yet-invoiced sales orders have promised (their remaining
 * quantity). That reservation is company-wide, because an order doesn't
 * name a warehouse, so it is taken off the warehouse being sold from — the
 * cautious reading. A draft invoice raised from an order already counts
 * towards that order's invoiced quantity, so it never reserves against itself.
 */
class StockAvailability
{
    public function mode(Company $company): string
    {
        return in_array($company->stock_control, ['warn', 'block'], true) ? $company->stock_control : 'off';
    }

    /** Base-unit quantity of each tracked item an invoice takes out (kits expanded into components). @return array<int,float> */
    public function needed(Invoice $invoice): array
    {
        $invoice->loadMissing('items.item.kitComponents.componentItem');
        $need = [];
        foreach ($invoice->items as $line) {
            if (! $line->item) {
                continue;
            }
            $base = $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id);
            foreach ($this->expand($line->item, $base) as $itemId => $qty) {
                $need[$itemId] = ($need[$itemId] ?? 0) + $qty;
            }
        }

        return $need;
    }

    public function onHand(int $itemId, ?int $warehouseId): float
    {
        return (float) ItemStock::where('item_id', $itemId)->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))->sum('quantity');
    }

    /** Promised on confirmed sales orders and not invoiced yet. */
    public function reserved(int $itemId): float
    {
        $lines = SalesOrderItem::with('item.kitComponents')
            ->whereHas('salesOrder', fn ($q) => $q->where('status', 'confirmed'))
            ->get();

        $total = 0.0;
        foreach ($lines as $line) {
            if (! $line->item) {
                continue;
            }
            $remaining = $line->remainingQuantity();
            if ($remaining <= 0) {
                continue;
            }
            $total += $this->expand($line->item, $line->item->baseQuantityFor($remaining, $line->unit_id))[$itemId] ?? 0;
        }

        return round($total, 3);
    }

    /** @return array<int, array{item: Item, needed: float, available: float}> */
    public function shortfalls(Invoice $invoice): array
    {
        $out = [];
        foreach ($this->needed($invoice) as $itemId => $needed) {
            $available = $this->onHand($itemId, $invoice->warehouse_id) - $this->reserved($itemId);
            if ($needed > $available + 0.0005) {
                $out[] = ['item' => Item::find($itemId), 'needed' => $needed, 'available' => $available];
            }
        }

        return $out;
    }

    /**
     * Applies the company's mode to an invoice about to deduct stock:
     * throws in block mode, flashes a warning in warn mode.
     */
    public function guardInvoice(Invoice $invoice): void
    {
        $mode = $this->mode($invoice->company);
        if ($mode === 'off' || ! $invoice->warehouse_id) {
            return;
        }
        $short = $this->shortfalls($invoice);
        if (! $short) {
            return;
        }

        $message = __('Not enough stock: :items.', ['items' => collect($short)->map(fn ($s) => __(':name (need :need, available :have)', [
            'name' => $s['item']?->name, 'need' => $this->fmt($s['needed']), 'have' => $this->fmt(max(0, $s['available'])),
        ]))->implode('; ')]);

        if ($mode === 'block') {
            throw new InsufficientStockException($message);
        }
        session()->flash('warning', $message);
    }

    /**
     * The same overselling control for stock that leaves by any route other
     * than an invoice or a POS sale — a write-down, goods issued to a project,
     * a purchase return, a bill voided after its goods arrived. Without it a
     * company on "block" still saw stock go negative through those screens.
     * Off does nothing; warn lets it through with a warning; block refuses.
     *
     * @param  array<int, float>  $needs  item_id => quantity in the item's base unit
     */
    public function guardOut(Company $company, array $needs, ?int $warehouseId): void
    {
        $mode = $this->mode($company);
        if ($mode === 'off' || ! $warehouseId || ! $needs) {
            return;
        }

        $short = [];
        foreach ($needs as $itemId => $needed) {
            $available = $this->onHand($itemId, $warehouseId) - $this->reserved($itemId);
            if ($needed > $available + 0.0005) {
                $short[] = ['item' => Item::find($itemId), 'needed' => $needed, 'available' => $available];
            }
        }
        if (! $short) {
            return;
        }

        $message = __('Not enough stock: :items.', ['items' => collect($short)->map(fn ($s) => __(':name (need :need, available :have)', [
            'name' => $s['item']?->name, 'need' => $this->fmt($s['needed']), 'have' => $this->fmt(max(0, $s['available'])),
        ]))->implode('; ')]);

        if ($mode === 'block') {
            throw new InsufficientStockException($message);
        }
        session()->flash('warning', $message);
    }

    /** POS: one line at a time against the register's warehouse (no order reservations are held back for walk-in sales? they are — same rule). */
    public function guardSale(Company $company, Item $item, int $warehouseId, float $quantity): void
    {
        if ($this->mode($company) !== 'block' || ! $item->track_inventory) {
            return;
        }
        foreach ($this->expand($item, $quantity) as $itemId => $qty) {
            $available = $this->onHand($itemId, $warehouseId) - $this->reserved($itemId);
            if ($qty > $available + 0.0005) {
                throw new InsufficientStockException(__('Not enough stock of :name (need :need, available :have).', [
                    'name' => Item::find($itemId)?->name, 'need' => $this->fmt($qty), 'have' => $this->fmt(max(0, $available)),
                ]));
            }
        }
    }

    /** item_id => qty for a plain tracked item, or each tracked component of a kit. @return array<int,float> */
    private function expand(Item $item, float $baseQty): array
    {
        if ($item->is_kit) {
            $out = [];
            foreach ($item->kitComponents as $c) {
                if ($c->componentItem?->track_inventory) {
                    $out[$c->component_item_id] = ($out[$c->component_item_id] ?? 0) + (float) $c->quantity * $baseQty;
                }
            }

            return $out;
        }

        return $item->track_inventory ? [$item->id => $baseQty] : [];
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2), '0'), '.');
    }
}
