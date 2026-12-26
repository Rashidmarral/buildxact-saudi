<?php

namespace App\Models;

use App\Support\Money;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InvoiceItem extends Model
{
    use \App\Models\Concerns\HasLineDiscount;

    protected $fillable = [
        'list_price', 'discount_type', 'discount_value',
        'invoice_id', 'item_id', 'unit_id', 'description', 'name_ar', 'item_description', 'quantity', 'unit_price',
        'unit_cost', 'sales_order_item_id', 'vat_rate', 'tax_rate_id', 'vat_amount', 'line_total', 'sort_order',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function deliveryNoteItems(): HasMany
    {
        return $this->hasMany(DeliveryNoteItem::class);
    }

    /**
     * How much of this line has already gone out on a non-cancelled
     * delivery note — the guard DeliveryNoteController relies on so a
     * company can split one invoice's shipment across several partial
     * delivery notes without ever shipping more than was invoiced.
     */
    public function deliveredQuantity(): float
    {
        return (float) $this->deliveryNoteItems()
            ->whereHas('deliveryNote', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->sum('quantity');
    }

    public function remainingQuantity(): float
    {
        return max((float) $this->quantity - $this->deliveredQuantity(), 0);
    }

    /**
     * Which managed TaxRate (Settings → Tax rates) this line's vat_rate
     * came from, if any — lets downstream code (e.g. ZATCA XML generation)
     * tell zero-rated and exempt apart, since both charge 0% but are
     * different legal categories. Null on older rows created before tax
     * rate management existed; every calculation still works off vat_rate
     * alone regardless.
     */
    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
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
     * A client with a fixed VAT treatment (export, exempt, outside VAT) always
     * sells at 0% and carries the matching ZATCA category and reason code —
     * unless the line was already given its own tax rate.
     */
    private function applyClientVatTreatment(): void
    {
        $client = $this->invoice?->client;
        if (! $client || ! $client->hasFixedVatTreatment() || $this->tax_rate_id) {
            return;
        }

        $this->vat_rate = 0;
        $this->tax_rate_id = TaxRate::forTreatment($client->company_id, $client->vat_treatment, $client->vat_exemption_reason_code, $client->vat_exemption_reason_text)->id;
    }

    public function recalculate(): void
    {
        $this->applyClientVatTreatment();

        $lineSubtotal = round($this->quantity * $this->unit_price, 2);
        $companyId = $this->invoice?->company_id;
        $this->vat_amount = Money::roundForCompany($lineSubtotal * ($this->vat_rate / 100), 2, $companyId);
        $this->line_total = Money::roundForCompany($lineSubtotal + $this->vat_amount, 2, $companyId);
    }
}
