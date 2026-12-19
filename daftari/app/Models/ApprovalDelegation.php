<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "While I am away, let this person approve in my place." For the dates given,
 * the delegate can approve whatever the delegator could (the approvals
 * permission and the approval-chain steps the delegator's roles cover).
 * Nothing else is shared, and a delegate cannot pass the delegation on.
 */
class ApprovalDelegation extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'delegator_id', 'delegate_id', 'created_by', 'starts_on', 'ends_on', 'note'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
    }

    public function delegator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegator_id');
    }

    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_id');
    }

    public function isActive(): bool
    {
        return $this->starts_on->lte(today()) && $this->ends_on->gte(today());
    }
}
