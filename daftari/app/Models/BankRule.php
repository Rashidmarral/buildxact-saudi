<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "If a statement line's description contains X, post it to account Y" —
 * for bank fees, interest, subscriptions and other movements that have no
 * source document to match against.
 */
class BankRule extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'bank_account_id', 'name', 'direction', 'contains', 'account_id',
        'memo', 'auto_apply', 'is_active', 'applied_count',
    ];

    protected function casts(): array
    {
        return ['auto_apply' => 'boolean', 'is_active' => 'boolean'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function matches(BankStatementLine $line, int $bankAccountId): bool
    {
        if ($this->bank_account_id && $this->bank_account_id !== $bankAccountId) {
            return false;
        }

        $amount = (float) $line->amount;

        if (($this->direction === 'in' && $amount <= 0) || ($this->direction === 'out' && $amount >= 0)) {
            return false;
        }

        return mb_stripos((string) $line->description.' '.(string) $line->reference, $this->contains) !== false;
    }
}
