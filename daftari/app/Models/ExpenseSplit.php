<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One category's share of a receipt that covers several kinds of spending. */
class ExpenseSplit extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'expense_id', 'expense_category_id', 'amount', 'gross_amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'gross_amount' => 'decimal:2'];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }
}
