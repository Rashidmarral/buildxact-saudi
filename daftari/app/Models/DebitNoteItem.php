<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DebitNoteItem extends Model
{
    protected $fillable = [
        'debit_note_id', 'unit_id', 'tax_rate_id', 'description', 'quantity',
        'unit_price', 'vat_rate', 'vat_amount', 'line_total',
    ];

    public function debitNote(): BelongsTo
    {
        return $this->belongsTo(DebitNote::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @see InvoiceItem::taxRate() */
    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    public function recalculate(): void
    {
        $lineSubtotal = round($this->quantity * $this->unit_price, 2);
        $companyId = $this->debitNote?->company_id;
        $this->vat_amount = Money::roundForCompany($lineSubtotal * ($this->vat_rate / 100), 2, $companyId);
        $this->line_total = Money::roundForCompany($lineSubtotal + $this->vat_amount, 2, $companyId);
    }
}
