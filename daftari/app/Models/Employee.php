<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Employee extends Model
{
    use BelongsToCompany, \App\Models\Concerns\RecordsChanges;

    public function changeLogFields(): array
    {
        return [
            'full_name' => __('Name'), 'national_id' => __('National ID / Iqama'), 'job_title' => __('Job title'), 'department' => __('Department'), 'cost_center_id' => __('Cost centre'),
            'employment_type' => __('Employment type'), 'iban' => __('IBAN'), 'bank_name' => __('Bank'),
            'basic_salary' => __('Basic salary'), 'housing_allowance' => __('Housing allowance'), 'transport_allowance' => __('Transport allowance'),
            'other_allowance' => __('Other allowance'), 'hire_date' => __('Hire date'), 'contract_end_date' => __('Contract end date'), 'status' => __('Status'),
        ];
    }

    public function changeLogMasked(): array
    {
        return ['iban', 'national_id'];
    }

    public function changeLogName(): string
    {
        return (string) $this->full_name;
    }

    protected $fillable = [
        'company_id', 'branch_id', 'employee_number', 'full_name', 'full_name_ar',
        'national_id', 'nationality', 'is_saudi', 'date_of_birth', 'gender',
        'mobile', 'email', 'address', 'job_title', 'department', 'cost_center_id', 'employment_type',
        'is_operator', 'license_number', 'license_expiry_date',
        'iqama_expiry_date', 'passport_number', 'passport_expiry_date', 'work_permit_expiry_date', 'health_card_expiry_date', 'contract_end_date',
        'hire_date', 'termination_date', 'status',
        'iban', 'bank_name', 'gosi_subscription_number',
        'basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowance',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_saudi' => 'boolean',
            'is_operator' => 'boolean',
            'date_of_birth' => 'date',
            'hire_date' => 'date',
            'termination_date' => 'date',
            'license_expiry_date' => 'date',
            'iqama_expiry_date' => 'date',
            'passport_expiry_date' => 'date',
            'work_permit_expiry_date' => 'date',
            'health_card_expiry_date' => 'date',
            'contract_end_date' => 'date',
            'basic_salary' => 'decimal:2',
            'housing_allowance' => 'decimal:2',
            'transport_allowance' => 'decimal:2',
            'other_allowance' => 'decimal:2',
        ];
    }

    /** Date columns that expire, with the label shown for each. */
    public static function expiryDocuments(): array
    {
        return [
            'iqama_expiry_date' => __('Iqama / national ID'),
            'passport_expiry_date' => __('Passport'),
            'work_permit_expiry_date' => __('Work permit'),
            'health_card_expiry_date' => __('Health card'),
            'license_expiry_date' => __('Driving licence'),
            'contract_end_date' => __('Contract end'),
        ];
    }

    /**
     * Documents of this employee that have expired or expire within $days,
     * as [label => Carbon], soonest first.
     */
    public function documentsExpiringWithin(int $days): array
    {
        $limit = now()->addDays($days)->endOfDay();
        $out = [];
        foreach (self::expiryDocuments() as $column => $label) {
            if ($this->{$column} && $this->{$column}->lte($limit)) {
                $out[$label] = $this->{$column};
            }
        }
        asort($out);

        return $out;
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function loans(): HasMany
    {
        return $this->hasMany(EmployeeLoan::class);
    }

    public function activeLoans(): HasMany
    {
        return $this->hasMany(EmployeeLoan::class)->where('status', 'active');
    }

    public function payrollRunItems(): HasMany
    {
        return $this->hasMany(PayrollRunItem::class);
    }

    public function endOfServiceSettlements(): HasMany
    {
        return $this->hasMany(EndOfServiceSettlement::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /** Audit finding CASH-02: cash advanced to this employee via a Payment Voucher. */
    public function paymentVouchers(): HasMany
    {
        return $this->hasMany(PaymentVoucher::class);
    }

    /** Cash repaid by this employee via a Receipt Voucher — the settlement side of an advance. */
    public function receiptVouchers(): HasMany
    {
        return $this->hasMany(ReceiptVoucher::class);
    }

    /** Real company expenses actually paid for out of this employee's cash advance — the other settlement side (see Expense::employee_id). */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function totalAdvanced(): float
    {
        return (float) $this->paymentVouchers()->where('status', 'issued')->sum('amount');
    }

    public function totalSettled(): float
    {
        return (float) $this->receiptVouchers()->where('status', 'issued')->sum('amount');
    }

    public function totalSpent(): float
    {
        return (float) $this->expenses()->sum('gross_amount');
    }

    /**
     * What this employee still holds (or owes back) out of every advance
     * they've ever been given: given minus whatever they've either spent
     * on real, itemized company expenses or physically returned unused.
     * Previously only subtracted returned cash — an advance Khalid had
     * genuinely spent on real purchases (recorded as Expense rows with
     * employee_id set) still showed as fully outstanding even though it
     * was no longer sitting in his pocket.
     */
    public function outstandingAdvanceTotal(): float
    {
        return round($this->totalAdvanced() - $this->totalSettled() - $this->totalSpent(), 2);
    }

    public function grossSalary(): float
    {
        return (float) $this->basic_salary + (float) $this->housing_allowance
            + (float) $this->transport_allowance + (float) $this->other_allowance;
    }
}
