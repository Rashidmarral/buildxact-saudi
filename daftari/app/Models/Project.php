<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Project extends Model
{
    use BelongsToCompany;

    public const TYPES = ['internal', 'service_tm', 'construction_contract', 'real_estate_development', 'maintenance_amc'];

    public const BILLING_TYPES = ['no_billing', 'fixed_price', 'time_and_material', 'milestones', 'progress_retention', 'recurring_amc', 'per_unit_sale'];

    public const COST_HEADS = ['labour', 'materials', 'subcontracts', 'equipment', 'expenses', 'other'];

    protected $fillable = [
        'company_id', 'code', 'name', 'name_ar', 'type', 'status', 'client_id',
        'business_location_id', 'project_manager_id', 'billing_type', 'default_tax_rate_id',
        'start_date', 'end_date', 'target_revenue', 'cost_ceiling', 'contract_value',
        'retention_percent', 'retention_calculated_on', 'advance_recovery_percent',
        'cost_center_id', 'site_address', 'city', 'description', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function businessLocation(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'business_location_id');
    }

    public function projectManager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'project_manager_id');
    }

    public function defaultTaxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class, 'default_tax_rate_id');
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function incomes(): HasMany
    {
        return $this->hasMany(Income::class);
    }

    /**
     * Quotations sent for this project. Not counted in revenue() — a
     * quotation is only an offer, not billed revenue — but linking it
     * lets a subcontracted job trace "client quoted/accepted this" back
     * to the project, the same way its Purchase Orders trace "we ordered
     * this from a sub-vendor for it" (see purchaseOrders()/bills()).
     */
    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class);
    }

    /**
     * Purchase Orders placed against this project — typically a
     * sub-vendor contracted to deliver the same scope the project's own
     * client quotation/invoice covers. Not counted in costs() itself
     * (an order isn't a cost until it's billed — see bills()), but
     * linking it here is what lets a main-vendor/sub-vendor job show its
     * subcontract commitments alongside the client side.
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function subcontracts(): HasMany
    {
        return $this->hasMany(Subcontract::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    /**
     * Cash & Banks vouchers/transfers tagged to this project — the actual
     * money movement behind revenue()/costs()' invoiced/billed figures.
     * See cashReceived()/cashPaid()/cashTransferredOut() below.
     */
    public function receiptVouchers(): HasMany
    {
        return $this->hasMany(ReceiptVoucher::class);
    }

    public function paymentVouchers(): HasMany
    {
        return $this->hasMany(PaymentVoucher::class);
    }

    public function bankTransfers(): HasMany
    {
        return $this->hasMany(BankTransfer::class);
    }

    /**
     * Payments recorded against this project's own invoices — the Sales
     * side of cashReceived() alongside receiptVouchers(). Only those
     * tagged to a bank account actually count there (see the class
     * docblock on InvoicePayment's migration): one with no account on
     * file was never tied to a specific account in the first place.
     */
    public function invoicePayments(): HasManyThrough
    {
        return $this->hasManyThrough(InvoicePayment::class, Invoice::class);
    }

    /**
     * Billed revenue: totals of every non-draft invoice linked to this
     * project — real numbers from real invoices, not a stored estimate.
     */
    public function revenue(): float
    {
        $base = $this->company?->currency;

        return round((float) $this->invoices()->issued()->get()->sum(fn (Invoice $invoice) => $invoice->totalInBase($base)), 2);
    }

    /**
     * Direct expenses plus every posted supplier Bill linked to this
     * project — the latter is what makes a subcontracted job's margin
     * real: a sub-vendor's Bill (raised from their PO) counts as project
     * cost the same way a client's Invoice counts as project revenue. A
     * draft or void Bill doesn't count yet, mirroring revenue()'s
     * exclusion of draft/cancelled invoices.
     */
    public function costs(): float
    {
        return (float) $this->expenses()->sum('amount')
            + $this->billedCosts()
            + (float) $this->projectCosts()->sum('amount')
            + $this->directPaymentVoucherCosts();
    }

    /**
     * Posted supplier bills linked to this project, each converted to the
     * base currency at its own booking rate so a foreign-currency bill
     * isn't added to the SAR costs as if it were SAR.
     */
    private function billedCosts(): float
    {
        $base = $this->company?->currency;

        return (float) $this->bills()->finalized()->get()->sum(fn (Bill $bill) => $bill->totalInBase($base));
    }

    /**
     * "many payment vouchers like payment out for a project... project
     * dashboard too much profit" — a Payment Voucher that settles a
     * Bill is already counted above via that Bill's own total (bills()
     * counts the full amount the moment it's posted, paid or not), so
     * adding the voucher too would double that same cost. Only the part
     * of a project-tagged voucher that ISN'T settling any bill — a
     * sub-vendor or labourer paid straight out of an account with no
     * Bill ever raised for it — was invisible to costs() entirely. A
     * voucher's bill_id is the older, one-shot "pay this bill directly"
     * link (the full amount settles exactly that one bill);
     * billPaymentAllocations is the newer, splittable "Link Existing
     * Payment" link (BillController::linkPayment()) that can cover more
     * than one bill, or only part of the voucher, leaving a genuine
     * remainder that still belongs here.
     */
    public function directPaymentVoucherCosts(): float
    {
        return (float) $this->paymentVouchers()
            ->where('status', 'issued')
            ->get()
            ->sum(function (PaymentVoucher $voucher) {
                $allocatedToBills = $voucher->bill_id
                    ? (float) $voucher->amount
                    : (float) $voucher->billPaymentAllocations()->sum('amount');

                return max(0, (float) $voucher->amount - $allocatedToBills);
            });
    }

    public function margin(): float
    {
        return $this->revenue() - $this->costs();
    }

    public function marginPercent(): ?float
    {
        $revenue = $this->revenue();

        return $revenue > 0 ? round(($this->margin() / $revenue) * 100, 1) : null;
    }

    /**
     * The four Project Cash Flow module figures — real cash in/out/moved
     * for this project, as distinct from revenue()/costs() above (which
     * are invoiced/billed amounts, not necessarily collected/paid yet).
     * The 'issued' status filter mirrors BankAccount::currentBalance()
     * exactly, so these numbers agree with what a bank statement for the
     * same vouchers would show.
     */
    public function cashReceived(): float
    {
        return (float) $this->receiptVouchers()->where('status', 'issued')->sum('amount')
            + (float) $this->invoicePayments()->whereNotNull('invoice_payments.bank_account_id')->sum('invoice_payments.amount')
            + (float) $this->incomes()->whereNotNull('bank_account_id')->sum('gross_amount');
    }

    /**
     * Payment Vouchers plus Expenses paid directly out of an account (an
     * Expense whose "Financial account" is something other than "Unpaid" —
     * see ExpenseController::store()). An unpaid Expense stays a payable
     * until it's later settled by a Payment Voucher, so it's excluded here
     * until then; the 'approved' filter mirrors postExpense() only ever
     * being called once an Expense clears approval.
     */
    public function cashPaid(): float
    {
        return (float) $this->paymentVouchers()->where('status', 'issued')->sum('amount')
            + (float) $this->expenses()->where('status', 'approved')->whereNotNull('bank_account_id')->sum('gross_amount');
    }

    /**
     * Purely informational: a transfer only moves money between two of the
     * company's own accounts (e.g. a bank withdrawal into a project's
     * petty cash) — it isn't spent yet, so it's deliberately excluded from
     * netCashPosition() below. Whatever is later actually paid out of the
     * destination account already shows up in cashPaid() once it happens.
     * A voided transfer (safe edit/delete, added later) never happened as
     * far as the books are concerned, so it's excluded here too.
     */
    public function cashTransferredOut(): float
    {
        return (float) $this->bankTransfers()->where('status', 'issued')->sum('amount');
    }

    /**
     * Deliberately cashReceived() - cashPaid() only — cashTransferredOut()
     * is excluded. A transfer just relocates money between the company's
     * own accounts (e.g. bank → petty cash); counting it here as well as
     * counting whatever is later paid out of that destination account
     * would spend the same money twice on this statement.
     */
    public function netCashPosition(): float
    {
        return $this->cashReceived() - $this->cashPaid();
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function boqItems(): HasMany
    {
        return $this->hasMany(ProjectBoqItem::class)->orderBy('sort_order');
    }

    public function budgetLines(): HasMany
    {
        return $this->hasMany(ProjectBudgetLine::class)->orderBy('sort_order');
    }

    /**
     * The project's own cost ledger (manual entries, machinery usage,
     * timesheets, material issues — see the migration's docblock).
     * Named projectCosts() to avoid colliding with costs() below, which
     * is the total-project-cost calculation this ledger feeds into.
     */
    public function projectCosts(): HasMany
    {
        return $this->hasMany(ProjectCost::class)->orderByDesc('cost_date');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(ProjectTask::class)->orderBy('sort_order');
    }

    public function timesheets(): HasMany
    {
        return $this->hasMany(ProjectTimesheet::class)->orderByDesc('work_date');
    }

    public function materialIssues(): HasMany
    {
        return $this->hasMany(ProjectMaterialIssue::class)->orderByDesc('issued_at');
    }

    public function machineryDeployments(): HasMany
    {
        return $this->hasMany(MachineryProjectDeployment::class);
    }

    public function changeOrders(): HasMany
    {
        return $this->hasMany(ProjectChangeOrder::class)->orderByDesc('id');
    }

    public function siteDiaryEntries(): HasMany
    {
        return $this->hasMany(ProjectSiteDiaryEntry::class)->orderByDesc('entry_date');
    }

    public function workOrders(): HasMany
    {
        return $this->hasMany(ProjectWorkOrder::class)->orderByDesc('id');
    }

    /**
     * contract_value stays the original signed figure; approved change
     * orders adjust it here rather than mutating the stored value, so
     * the contract's own history is never overwritten by a later
     * variation.
     */
    public function effectiveContractValue(): float
    {
        return (float) $this->contract_value + (float) $this->changeOrders()->where('status', 'approved')->sum('amount');
    }

    /**
     * Phase 5 — Billing. The contract/fixed-price/recurring balance
     * still to invoice: the effective contract value minus everything
     * already billed (revenue() — non-draft/cancelled invoice totals,
     * the same figure the Overview tab's margin already uses).
     */
    public function remainingContractBalance(): float
    {
        return max(0, round($this->effectiveContractValue() - $this->revenue(), 2));
    }

    public function retentionHeldTotal(): float
    {
        return (float) $this->invoices()->issued()->sum('retention_amount');
    }

    /** Approved, billable timesheets not yet included on any invoice. */
    public function uninvoicedBillableTimesheets(): HasMany
    {
        return $this->timesheets()->where('status', 'approved')->where('billable', true)->whereNull('invoiced_at');
    }

    /** Billable project-cost ledger rows not yet included on any invoice. */
    public function uninvoicedBillableCosts(): HasMany
    {
        return $this->projectCosts()->where('billable', true)->whereNull('invoiced_at');
    }
}
