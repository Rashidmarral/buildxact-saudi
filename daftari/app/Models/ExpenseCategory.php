<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'name', 'name_ar', 'code', 'parent_category_id', 'linked_account_id',
        'is_direct_cost', 'requires_project', 'monthly_limit', 'vat_eligible', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_direct_cost' => 'boolean',
            'requires_project' => 'boolean',
            'monthly_limit' => 'decimal:2',
            'vat_eligible' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_category_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_category_id');
    }

    public function linkedAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'linked_account_id');
    }

    /**
     * A heads-up (never a block) when this month's spending in the category
     * has passed its monthly limit. Counts approved and awaiting-approval
     * expenses dated in the same calendar month as $date. Null when the
     * category has no limit or is still within it.
     */
    public function monthlyLimitWarning(\DateTimeInterface $date): ?string
    {
        if ($this->monthly_limit === null || (float) $this->monthly_limit <= 0) {
            return null;
        }

        $from = \Illuminate\Support\Carbon::instance($date)->startOfMonth();

        $spent = (float) $this->expenses()
            ->whereIn('status', ['approved', 'pending_approval'])
            ->whereBetween('expense_date', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])
            ->sum('gross_amount');

        if ($spent <= (float) $this->monthly_limit) {
            return null;
        }

        return __(':category spending is :spent this month, over its limit of :limit.', [
            'category' => $this->name,
            'spent' => number_format($spent, 2),
            'limit' => number_format((float) $this->monthly_limit, 2),
        ]);
    }
}
