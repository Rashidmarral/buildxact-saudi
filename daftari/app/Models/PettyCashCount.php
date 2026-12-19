<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PettyCashCount extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'bank_account_id', 'created_by', 'counted_on', 'book_balance', 'counted_amount', 'difference', 'note'];

    protected function casts(): array
    {
        return ['counted_on' => 'date', 'book_balance' => 'decimal:2', 'counted_amount' => 'decimal:2', 'difference' => 'decimal:2'];
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }
}
