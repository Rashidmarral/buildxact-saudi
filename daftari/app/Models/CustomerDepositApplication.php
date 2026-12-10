<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Draws down part of a customer deposit against an invoice. The deposit
 * already credited the client's receivable and the invoice already debited
 * it, so applying one needs no journal entry — it only settles the invoice's
 * balance due and shrinks the deposit's unapplied remainder.
 */
class CustomerDepositApplication extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'receipt_voucher_id', 'invoice_id', 'applied_by', 'amount', 'applied_on'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'applied_on' => 'date'];
    }

    public function receiptVoucher(): BelongsTo
    {
        return $this->belongsTo(ReceiptVoucher::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
