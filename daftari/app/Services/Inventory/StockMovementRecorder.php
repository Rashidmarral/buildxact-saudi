<?php

namespace App\Services\Inventory;

use App\Models\ItemStock;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Turns an ItemStock quantity change into a stock_movements row.
 *
 * The screen that moved the stock is read from the current request's route
 * (its name, and the first route-bound model — the invoice, bill, transfer…)
 * so every existing stock path is covered without touching it. Outside a web
 * request (queue, console) the movement is still recorded, just unlabelled.
 */
class StockMovementRecorder
{
    /** Route-name segment => label shown on the stock card. */
    public const LABELS = [
        'invoices' => 'Sales invoice',
        'credit-notes' => 'Credit note',
        'bills' => 'Supplier bill',
        'purchase-returns' => 'Purchase return',
        'goods-receipts' => 'Goods receipt',
        'pos' => 'POS sale',
        'stock-adjustments' => 'Stock adjustment',
        'physical-counts' => 'Physical count',
        'stock-transfers' => 'Stock transfer',
        'item-lots' => 'Lot receipt / use',
        'projects' => 'Project material issue',
        'opening-stock' => 'Opening stock',
        'delivery-notes' => 'Delivery note',
    ];

    public static function record(ItemStock $stock, float $delta): void
    {
        if (abs($delta) < 0.00005 || ! $stock->company_id || ! $stock->item_id) {
            return;
        }

        $reason = null;
        $sourceType = null;
        $sourceId = null;

        try {
            $route = app()->bound('request') ? request()->route() : null;
            if ($route) {
                $reason = $route->getName();
                foreach ($route->parameters() as $parameter) {
                    if ($parameter instanceof Model && $parameter->getKey()) {
                        $sourceType = $parameter->getMorphClass();
                        $sourceId = $parameter->getKey();
                        break;
                    }
                }
            }
        } catch (\Throwable) {
            // Labelling is best-effort; the quantity trail matters more.
        }

        StockMovement::withoutGlobalScopes()->create([
            'company_id' => $stock->company_id,
            'item_id' => $stock->item_id,
            'warehouse_id' => $stock->warehouse_id,
            'quantity_delta' => round($delta, 4),
            'balance_after' => round((float) $stock->quantity, 4),
            'reason' => $reason ? mb_substr($reason, 0, 120) : null,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'user_id' => Auth::id(),
            'created_at' => now(),
        ]);
    }

    /** Friendly label for a stored route name, e.g. app.invoices.send => Sales invoice. */
    public static function label(?string $reason): string
    {
        if (! $reason) {
            return 'Stock update';
        }

        foreach (explode('.', $reason) as $segment) {
            if (isset(self::LABELS[$segment])) {
                return self::LABELS[$segment];
            }
        }

        return 'Stock update';
    }
}
