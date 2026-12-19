<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncomeTaxCalculation extends Model
{
    use BelongsToCompany;

    /** Fixed by the Income Tax Law — not a company or filing-calendar choice, unlike Zakat's Hijri/Gregorian rate. */
    public const RATE = 0.20;

    protected $fillable = [
        'company_id', 'created_by', 'period_end_date', 'profit_before_tax',
        'non_saudi_ownership_percent', 'disallowed_expenses', 'other_adjustments',
        'taxable_profit', 'tax_due', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'period_end_date' => 'date',
            'profit_before_tax' => 'decimal:2',
            'non_saudi_ownership_percent' => 'decimal:2',
            'disallowed_expenses' => 'decimal:2',
            'other_adjustments' => 'decimal:2',
            'taxable_profit' => 'decimal:2',
            'tax_due' => 'decimal:2',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
