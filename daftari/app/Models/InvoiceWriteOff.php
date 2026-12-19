<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An uncollectable balance written off to a bad-debt expense account
 * (Dr expense / Cr the client's receivable). It does NOT adjust VAT — to
 * recover output VAT on a bad debt, issue a credit note instead.
 */
class InvoiceWriteOff extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'invoice_id', 'expense_account_id', 'created_by', 'amount', 'written_off_on', 'reason', 'is_rounding', 'status', 'reversed_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'written_off_on' => 'date', 'reversed_at' => 'datetime', 'is_rounding' => 'boolean'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }
}
