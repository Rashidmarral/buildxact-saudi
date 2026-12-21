<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Expense extends Model
{
    use BelongsToCompany, SoftDeletes;

    public const TAX_CATEGORIES = ['standard_15', 'zero_rated', 'exempt'];

    protected $fillable = [
        'company_id', 'expense_number', 'expense_category_id', 'project_id', 'cost_center_id', 'machinery_asset_id', 'machinery_hire_in_contract_id', 'bank_account_id', 'employee_id', 'paid_by_owner', 'account_id', 'created_by',
        'vendor_name', 'description', 'amount', 'gross_amount', 'vat_amount', 'tax_category',
        'reference', 'expense_date', 'receipt_path',
        'status', 'approved_by', 'approved_at', 'rejection_reason',
        // Not set from form input — only ever written by the one-time
        // ManualJournalEntryExpenseBackfillSeeder.
        'linked_journal_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date',
            'approved_at' => 'datetime',
            'paid_by_owner' => 'boolean',
        ];
    }

    /**
     * "expenses, ... anything else that fall in this category" — unlike
     * Bills/Vouchers, an Expense never had its own sequential document
     * number at all, so every existing row stays null until an admin
     * runs the renumbering tool, which assigns one to every expense
     * (oldest date first) in one pass. A newly created expense gets its
     * number immediately, same as every other document type.
     */
    protected static function booted(): void
    {
        static::creating(function (Expense $expense) {
            if (empty($expense->expense_number) && $expense->company_id) {
                $expense->expense_number = Company::query()->whereKey($expense->company_id)->firstOrFail()->nextExpenseNumber();
            }
        });
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function splits(): HasMany
    {
        return $this->hasMany(ExpenseSplit::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function machinery(): BelongsTo
    {
        return $this->belongsTo(MachineryAsset::class, 'machinery_asset_id');
    }

    public function hireInContract(): BelongsTo
    {
        return $this->belongsTo(MachineryHireInContract::class, 'machinery_hire_in_contract_id');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /** Set when this expense was paid out of an employee's own cash advance rather than a real bank/cash account — see EMPLOYEE_ADVANCES in LedgerPostingService::postExpense(). */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Set only by ManualJournalEntryExpenseBackfillSeeder — the manual
     * journal entry this Expense row mirrors for display purposes. No GL
     * entry of this Expense's own exists; the real posting is this one.
     */
    public function linkedJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'linked_journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function paymentVouchers(): HasMany
    {
        return $this->hasMany(PaymentVoucher::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * True once at least one Payment Voucher has settled this accrued
     * expense (see LedgerPostingService::postPaymentVoucher() — a
     * voucher with expense_id set relieves Accounts Payable for it).
     * Used to tell an owner-paid reimbursement apart from one still
     * outstanding, without a redundant status column that could drift
     * out of sync with the vouchers actually posted against it.
     */
    public function isSettled(): bool
    {
        return $this->paymentVouchers()->exists();
    }

    /**
     * What is still owed on this accrued expense: the full amount credited
     * to Accounts Payable when it was recorded (net plus VAT) less every
     * payment voucher already raised against it. Voided and rejected
     * vouchers no longer count; ones still awaiting approval do, so two
     * pending vouchers can't both claim the same balance.
     */
    public function remainingToPay(?int $ignoreVoucherId = null): float
    {
        $paid = (float) $this->paymentVouchers()
            ->whereNotIn('status', ['void', 'rejected'])
            ->when($ignoreVoucherId, fn ($q) => $q->where('id', '!=', $ignoreVoucherId))
            ->sum('amount');

        return round((float) $this->amount + (float) $this->vat_amount - $paid, 2);
    }

    public static function taxRateFor(string $taxCategory): float
    {
        return $taxCategory === 'standard_15' ? 15.0 : 0.0;
    }

    /** Only expenses that count in the books and VAT: not rejected and not still awaiting approval (nothing is posted until approval). */
    public function scopeCounted(Builder $query): Builder
    {
        return $query->whereNotIn($query->qualifyColumn('status'), ['pending_approval', 'rejected']);
    }
}
