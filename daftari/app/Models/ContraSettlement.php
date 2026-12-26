<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer who is also a supplier: what they owe us is offset against what
 * we owe them, with no cash moving. Posts Dr Accounts Payable (supplier) /
 * Cr Accounts Receivable (client) and records an InvoicePayment and a
 * BillPayment (method "contra") so both sides show as settled.
 */
class ContraSettlement extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'client_id', 'supplier_id', 'amount', 'date', 'notes', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date', 'amount' => 'decimal:2'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ContraSettlementAllocation::class);
    }

    public function reference(): string
    {
        return 'CONTRA-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }
}
