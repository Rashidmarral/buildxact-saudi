<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeLoanRepayment extends Model
{
    protected $fillable = ['employee_loan_id', 'payroll_run_id', 'amount', 'repaid_on'];

    protected function casts(): array
    {
        return ['repaid_on' => 'date', 'amount' => 'decimal:2'];
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(EmployeeLoan::class, 'employee_loan_id');
    }
}
