<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A staff member's claim for money they spent on the company's behalf.
 * Approving it books one expense per line as "paid personally" (the same
 * mechanism as owner reimbursements: an accrued payable to the claimant),
 * which is then settled with an ordinary payment voucher.
 */
class ExpenseClaim extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'submitted_by', 'approved_by', 'claim_number', 'title', 'cost_center_id', 'notes', 'status', 'total', 'advance_amount',
        'submitted_at', 'approved_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    public function getRouteKeyName(): string
    {
        return 'claim_number';
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ExpenseClaimItem::class)->orderBy('expense_date')->orderBy('id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'rejected'], true);
    }

    /** Approved and every resulting expense has been paid back. */
    public function isPaid(): bool
    {
        return $this->status === 'approved'
            && $this->items->isNotEmpty()
            && $this->items->every(fn (ExpenseClaimItem $i) => $i->expense && $i->expense->isSettled());
    }

    public static function nextNumber(int $companyId): string
    {
        $last = static::withoutGlobalScopes()->where('company_id', $companyId)->orderByDesc('id')->value('claim_number');
        $n = $last && preg_match('/(\d+)$/', $last, $m) ? ((int) $m[1]) + 1 : 1;

        return 'EXC-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT);
    }
}
