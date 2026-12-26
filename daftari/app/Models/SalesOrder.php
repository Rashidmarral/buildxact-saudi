<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer's confirmed order, between the quotation and the invoice.
 * Nothing posts to the ledger — it only records what was promised and how
 * much of it has been invoiced so far (through the invoices raised from it).
 */
class SalesOrder extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'client_id', 'quotation_id', 'created_by', 'order_number', 'order_date', 'expected_date',
        'status', 'currency', 'customer_po', 'subtotal', 'vat_total', 'total', 'notes', 'emailed_at', 'emailed_to',
    ];

    protected function casts(): array
    {
        return ['order_date' => 'date', 'emailed_at' => 'datetime', 'expected_date' => 'date', 'subtotal' => 'decimal:2', 'vat_total' => 'decimal:2', 'total' => 'decimal:2'];
    }

    public function pdfData(): array
    {
        $this->loadMissing('items', 'client');

        $doc = [
            'type_label' => __('Sales Order'),
            'type_label_ar' => 'أمر بيع',
            'number' => $this->order_number,
            'date_label' => __('Order date'),
            'date' => $this->order_date,
            'date2_label' => __('Expected delivery'),
            'date2_label_ar' => 'التسليم المتوقع',
            'date2' => $this->expected_date,
            'ref_no' => $this->customer_po,
            'party_label' => __('To'),
            'party_label_ar' => 'العميل',
            'party' => $this->client,
            'allows_english_only' => true,
            'lines' => $this->items,
            'subtotal' => $this->subtotal,
            'line_discount_total' => round((float) $this->items->sum(fn ($item) => $item->lineDiscountTotal()), 2),
            'vat_total' => $this->vat_total,
            'total' => $this->total,
            'notes' => $this->notes,
        ];

        return ['doc' => $doc, 'company' => $this->company, 'template' => $this->company->templateFor('invoice', $this->client)];
    }

    public function getRouteKeyName(): string
    {
        return 'order_number';
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class)->orderBy('sort_order');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public static function nextNumber(int $companyId): string
    {
        $n = static::withoutGlobalScopes()->where('company_id', $companyId)->count() + 1;

        do {
            $number = 'SO-'.str_pad((string) $n++, 5, '0', STR_PAD_LEFT);
        } while (static::withoutGlobalScopes()->where('company_id', $companyId)->where('order_number', $number)->exists());

        return $number;
    }

    public function recalculate(): void
    {
        $this->load('items');
        $this->subtotal = round($this->items->sum(fn ($i) => (float) $i->quantity * (float) $i->unit_price), 2);
        $this->vat_total = round($this->items->sum('vat_amount'), 2);
        $this->total = round($this->subtotal + $this->vat_total, 2);
        $this->save();
    }

    /** draft / confirmed / cancelled from the record; confirmed ones read as partially_invoiced / invoiced from the lines. */
    public function fulfilmentStatus(): string
    {
        if ($this->status !== 'confirmed') {
            return $this->status;
        }

        $remaining = $this->items->sum(fn (SalesOrderItem $i) => $i->remainingQuantity());
        $ordered = (float) $this->items->sum('quantity');

        if ($remaining <= 0.0005) {
            return 'invoiced';
        }

        return $remaining < $ordered - 0.0005 ? 'partially_invoiced' : 'confirmed';
    }
}
