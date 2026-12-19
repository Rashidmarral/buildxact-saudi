<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrderItem extends Model
{
    protected $fillable = [
        'purchase_order_id', 'item_id', 'unit_id', 'description', 'name_ar', 'item_description', 'quantity', 'unit_price',
        'vat_rate', 'vat_amount', 'line_total', 'sort_order',
    ];

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function billItems(): HasMany
    {
        return $this->hasMany(BillItem::class);
    }

    /**
     * How much of this line has already been billed — void bills don't
     * count, since a voided bill never actually received/committed to
     * anything against the order.
     */
    public function billedQuantity(): float
    {
        return (float) $this->billItems()
            ->whereHas('bill', fn ($q) => $q->where('status', '!=', 'void'))
            ->sum('quantity');
    }

    public function goodsReceiptItems(): HasMany
    {
        return $this->hasMany(GoodsReceiptItem::class);
    }

    /** Quantity received on non-void goods receipts. */
    public function receivedQuantity(): float
    {
        return (float) $this->goodsReceiptItems()
            ->whereHas('goodsReceipt', fn ($q) => $q->where('status', '!=', 'void'))
            ->sum('quantity');
    }

    /** Ordered quantity not yet received. */
    public function receivableQuantity(): float
    {
        return max(0, round((float) $this->quantity - $this->receivedQuantity(), 2));
    }

    /** Received but not yet billed — the most a bill may cover under 3-way matching. */
    public function billableReceivedQuantity(): float
    {
        return max(0, round($this->receivedQuantity() - $this->billedQuantity(), 2));
    }

    public function remainingQuantity(): float
    {
        return max(0, round((float) $this->quantity - $this->billedQuantity(), 2));
    }

    public function recalculate(): void
    {
        $lineSubtotal = $this->quantity * $this->unit_price;
        $companyId = $this->purchaseOrder?->company_id;
        $this->vat_amount = Money::roundForCompany($lineSubtotal * ($this->vat_rate / 100), 2, $companyId);
        $this->line_total = Money::roundForCompany($lineSubtotal + $this->vat_amount, 2, $companyId);
    }
}
