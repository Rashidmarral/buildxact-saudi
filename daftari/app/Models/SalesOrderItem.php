<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesOrderItem extends Model
{
    use \App\Models\Concerns\HasLineDiscount;

    protected $fillable = ['sales_order_id', 'item_id', 'unit_id', 'description', 'quantity', 'unit_price', 'vat_rate', 'vat_amount', 'line_total', 'sort_order', 'list_price', 'discount_type', 'discount_value'];

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** Quantity already on a live (not cancelled, not deleted) invoice raised from this order. */
    public function invoicedQuantity(): float
    {
        return round((float) InvoiceItem::where('sales_order_item_id', $this->id)
            ->whereHas('invoice', fn ($q) => $q->whereNotIn('status', ['cancelled']))
            ->sum('quantity'), 3);
    }

    public function deliveryNoteItems(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DeliveryNoteItem::class);
    }

    /** Quantity already on an issued (not cancelled) delivery note raised from this order. */
    public function deliveredQuantity(): float
    {
        return round((float) $this->deliveryNoteItems()
            ->whereHas('deliveryNote', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->sum('quantity'), 3);
    }

    public function remainingToDeliver(): float
    {
        return max(0.0, round((float) $this->quantity - $this->deliveredQuantity(), 3));
    }

    public function remainingQuantity(): float
    {
        return max(0.0, round((float) $this->quantity - $this->invoicedQuantity(), 3));
    }
}
