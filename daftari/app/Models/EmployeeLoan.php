<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EmployeeLoan extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'employee_id', 'bank_account_id', 'created_by', 'loan_number', 'issued_on', 'principal', 'instalment', 'status', 'notes'];

    protected function casts(): array
    {
        return ['issued_on' => 'date', 'principal' => 'decimal:2', 'instalment' => 'decimal:2'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function repayments(): HasMany
    {
        return $this->hasMany(EmployeeLoanRepayment::class);
    }

    public function repaid(): float
    {
        return round((float) $this->repayments()->sum('amount'), 2);
    }

    public function remaining(): float
    {
        return max(0.0, round((float) $this->principal - $this->repaid(), 2));
    }

    /** What the next payroll run should take for this loan: one instalment, never more than is left. */
    public function nextDeduction(): float
    {
        return $this->status === 'active' ? min((float) $this->instalment, $this->remaining()) : 0.0;
    }

    public static function nextNumber(int $companyId): string
    {
        $n = static::withoutGlobalScopes()->where('company_id', $companyId)->count() + 1;

        do {
            $number = 'LN-'.str_pad((string) $n++, 4, '0', STR_PAD_LEFT);
        } while (static::withoutGlobalScopes()->where('company_id', $companyId)->where('loan_number', $number)->exists());

        return $number;
    }
}
