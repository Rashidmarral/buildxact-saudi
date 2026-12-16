<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollRunItem extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'payroll_run_id', 'employee_id',
        'basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowance',
        'gross_salary', 'gosi_employee_contribution', 'gosi_employer_contribution',
        'other_deductions', 'loan_deduction', 'net_salary', 'days_worked', 'notes',
        'overtime_hours', 'overtime_pay', 'absence_days', 'absence_deduction', 'bonus_amount', 'bonus_note',
    ];

    protected function casts(): array
    {
        return [
            'basic_salary' => 'decimal:2',
            'housing_allowance' => 'decimal:2',
            'transport_allowance' => 'decimal:2',
            'other_allowance' => 'decimal:2',
            'gross_salary' => 'decimal:2',
            'gosi_employee_contribution' => 'decimal:2',
            'gosi_employer_contribution' => 'decimal:2',
            'other_deductions' => 'decimal:2',
            'loan_deduction' => 'decimal:2',
            'net_salary' => 'decimal:2',
            'overtime_hours' => 'decimal:2',
            'overtime_pay' => 'decimal:2',
            'bonus_amount' => 'decimal:2',
            'absence_days' => 'decimal:2',
            'absence_deduction' => 'decimal:2',
        ];
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
