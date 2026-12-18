<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\ComputesDiscount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class PurchaseOrder extends Model
{
    use BelongsToCompany, \App\Models\Concerns\RestrictedToUserBranch, ComputesDiscount;

    /** Routes by the document's own number, not the internal id — see Invoice::getRouteKeyName(). */
    public function getRouteKeyName(): string
    {
        return 'po_number';
    }

    protected $fillable = [
        'company_id', 'supplier_id', 'project_id', 'branch_id', 'created_by', 'converted_bill_id',
        'po_number', 'emailed_at', 'emailed_to', 'quotation_reference', 'status', 'order_date', 'expected_date', 'subtotal',
        'discount_total', 'discount_type', 'discount_value', 'vat_total', 'total', 'notes',
        'approved_by', 'approved_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'expected_date' => 'date',
            'approved_at' => 'datetime',
            'emailed_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function convertedBill(): BelongsTo
    {
        return $this->belongsTo(Bill::class, 'converted_bill_id');
    }

    public function goodsReceipts(): HasMany
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * Every bill raised against this order — a PO can be billed across
     * several deliveries, not just the single converted_bill_id the
     * one-shot conversion used to leave behind.
     */
    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    public function isFullyBilled(): bool
    {
        return $this->items->every(fn (PurchaseOrderItem $item) => $item->remainingQuantity() <= 0.01);
    }

    public function hasAnyBilledQuantity(): bool
    {
        return $this->items->contains(fn (PurchaseOrderItem $item) => $item->billedQuantity() > 0.01);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function recalculateTotals(): void
    {
        $items = $this->items;

        $this->subtotal = $items->sum(fn ($item) => $item->quantity * $item->unit_price);
        $this->discount_total = $this->computeDiscountTotal($this->subtotal);
        $this->vat_total = $this->discountedVatTotal($this->subtotal, $items->sum('vat_amount'), $this->discount_total);
        $this->total = $this->subtotal - $this->discount_total + $this->vat_total;

        $this->save();
    }

    /**
     * The view data documents.print.purchase-order-pdf needs to render
     * this order — moved here (from inline code in
     * PurchaseOrderController::downloadPdf()) so anything that needs
     * this PO's own rendered PDF, such as CompanyLetterController
     * merging a referenced purchase order into a letter's combined
     * download, can build it without reaching into the controller.
     * Mirrors Quotation::pdfData()'s equivalent extraction.
     */
    public function pdfData(): array
    {
        $this->loadMissing('items', 'supplier', 'project');

        return [
            'doc' => [
                'lines' => $this->items,
                'subtotal' => $this->subtotal,
                'discount_total' => $this->discount_total,
                'vat_total' => $this->vat_total,
                'total' => $this->total,
            ],
            'order' => $this,
        ];
    }
}
