<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One employee's attendance summary for a payroll month: unpaid absence
 * days and overtime hours. Payroll generation reads this to prorate pay
 * and add overtime.
 */
class AttendanceEntry extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'employee_id', 'period_month', 'period_year', 'absence_days', 'overtime_hours', 'notes'];

    protected function casts(): array
    {
        return ['absence_days' => 'decimal:2', 'overtime_hours' => 'decimal:2'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
