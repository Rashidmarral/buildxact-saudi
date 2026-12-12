<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VatReturnPeriodPayment extends Model
{
    protected $fillable = [
        'vat_return_period_id', 'bank_account_id', 'created_by', 'amount', 'overpaid_amount', 'paid_at', 'reference',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'overpaid_amount' => 'decimal:2',
            'paid_at' => 'date',
        ];
    }

    public function vatReturnPeriod(): BelongsTo
    {
        return $this->belongsTo(VatReturnPeriod::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
