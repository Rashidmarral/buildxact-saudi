<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountMergeSource extends Model
{
    protected $fillable = ['account_merge_id', 'account_id', 'net_balance', 'prior_state'];

    protected function casts(): array
    {
        return ['net_balance' => 'decimal:2', 'prior_state' => 'array'];
    }

    public function merge(): BelongsTo
    {
        return $this->belongsTo(AccountMerge::class, 'account_merge_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withoutGlobalScopes();
    }
}
