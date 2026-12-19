<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReturnItem extends Model
{
    protected $fillable = [
        'purchase_return_id', 'bill_item_id', 'unit_id', 'description', 'name_ar', 'item_description', 'quantity',
        'unit_price', 'vat_rate', 'vat_amount', 'line_total',
    ];

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    public function billItem(): BelongsTo
    {
        return $this->belongsTo(BillItem::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function recalculate(): void
    {
        $lineSubtotal = $this->quantity * $this->unit_price;
        $companyId = $this->purchaseReturn?->company_id;
        $this->vat_amount = Money::roundForCompany($lineSubtotal * ($this->vat_rate / 100), 2, $companyId);
        $this->line_total = Money::roundForCompany($lineSubtotal + $this->vat_amount, 2, $companyId);
    }
}
