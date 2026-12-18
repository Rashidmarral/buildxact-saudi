<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GiftCard extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'code', 'initial_amount', 'balance', 'status', 'expires_at', 'holder_name', 'notes', 'issued_by'];

    protected function casts(): array
    {
        return ['initial_amount' => 'decimal:2', 'balance' => 'decimal:2', 'expires_at' => 'date'];
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(GiftCardRedemption::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->endOfDay()->isPast();
    }

    public function isUsable(): bool
    {
        return $this->status === 'active' && ! $this->isExpired() && (float) $this->balance > 0;
    }
}
