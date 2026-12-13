<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A record of goods physically received against a purchase order. It is a
 * control document only: it posts nothing to the ledger and moves no stock
 * (stock still comes in when the bill is posted). It exists so the bill can
 * be matched against what actually arrived (the "3-way match").
 */
class GoodsReceipt extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'purchase_order_id', 'supplier_id', 'received_by', 'receipt_number',
        'received_date', 'delivery_note_reference', 'notes', 'status',
    ];

    protected function casts(): array
    {
        return ['received_date' => 'date'];
    }

    public function getRouteKeyName(): string
    {
        return 'receipt_number';
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(GoodsReceiptItem::class);
    }

    public function isVoid(): bool
    {
        return $this->status === 'void';
    }

    /** The next GRN-00001 style number for a company (call inside a transaction). */
    public static function nextNumber(int $companyId): string
    {
        $last = static::withoutGlobalScopes()->where('company_id', $companyId)->orderByDesc('id')->value('receipt_number');
        $n = $last && preg_match('/(\d+)$/', $last, $m) ? ((int) $m[1]) + 1 : 1;

        return 'GRN-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }
}
