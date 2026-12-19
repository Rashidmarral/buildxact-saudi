<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuotationItem extends Model
{
    use \App\Models\Concerns\HasLineDiscount;

    protected $fillable = [
        'list_price', 'discount_type', 'discount_value',
        'quotation_id', 'item_id', 'unit_id', 'description', 'name_ar', 'item_description', 'quantity', 'unit_price', 'cost_price',
        'vat_rate', 'vat_amount', 'line_total', 'sort_order', 'is_optional', 'optional_accepted',
    ];

    protected function casts(): array
    {
        return ['is_optional' => 'boolean', 'optional_accepted' => 'boolean'];
    }

    /** A normal line always counts; an optional extra counts only once accepted. */
    public function counts(): bool
    {
        return ! $this->is_optional || $this->optional_accepted;
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function recalculate(): void
    {
        $lineSubtotal = $this->quantity * $this->unit_price;
        $companyId = $this->quotation?->company_id;
        $this->vat_amount = Money::roundForCompany($lineSubtotal * ($this->vat_rate / 100), 2, $companyId);
        $this->line_total = Money::roundForCompany($lineSubtotal + $this->vat_amount, 2, $companyId);
    }

    /** Null when no cost_price was entered — margin isn't known, not zero. */
    public function marginAmount(): ?float
    {
        return $this->cost_price !== null
            ? round(((float) $this->unit_price - (float) $this->cost_price) * (float) $this->quantity, 2)
            : null;
    }
}
