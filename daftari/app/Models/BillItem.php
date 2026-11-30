<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BillItem extends Model
{
    protected $fillable = [
        'bill_id', 'item_id', 'unit_id', 'account_id', 'purchase_order_item_id', 'description', 'name_ar', 'item_description', 'quantity', 'unit_price',
        'vat_rate', 'vat_amount', 'line_total', 'sort_order',
    ];

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /**
     * Per-line override of which GL account this line's (non-inventory)
     * cost posts to when the bill is posted — e.g. picking Fixed Assets
     * instead of the default Operating Expenses account for a line that's
     * really a capital purchase. Null keeps the default — see
     * LedgerPostingService::postBillPosted().
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /**
     * Set once this line has been registered in the Fixed Asset Register
     * (see FixedAssetController::create()'s ?bill_item_id= flow) — lets
     * the Bill's own show page offer "Register as Fixed Asset" only for
     * a line that isn't tracked there yet.
     */
    public function fixedAsset(): HasOne
    {
        return $this->hasOne(FixedAsset::class, 'linked_bill_item_id');
    }

    public function recalculate(): void
    {
        $lineSubtotal = $this->quantity * $this->unit_price;
        $companyId = $this->bill?->company_id;
        $this->vat_amount = Money::roundForCompany($lineSubtotal * ($this->vat_rate / 100), 2, $companyId);
        $this->line_total = Money::roundForCompany($lineSubtotal + $this->vat_amount, 2, $companyId);
    }
}
