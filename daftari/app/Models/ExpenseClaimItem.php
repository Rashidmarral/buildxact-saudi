<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpenseClaimItem extends Model
{
    protected $fillable = ['expense_claim_id', 'expense_category_id', 'expense_id', 'expense_date', 'vendor_name', 'description', 'gross_amount', 'tax_category', 'kind', 'quantity', 'unit_rate'];

    protected function casts(): array
    {
        return ['expense_date' => 'date'];
    }

    public const KINDS = ['expense', 'mileage', 'per_diem'];

    /** "120 km × 0.50" / "3 days × 150.00" for allowance lines, null for ordinary expenses. */
    public function allowanceNote(): ?string
    {
        if ($this->kind === 'expense' || $this->quantity === null) {
            return null;
        }

        return rtrim(rtrim(number_format((float) $this->quantity, 2), '0'), '.').' '.($this->kind === 'mileage' ? __('km') : __('days')).' × '.number_format((float) $this->unit_rate, 2);
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(ExpenseClaim::class, 'expense_claim_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
