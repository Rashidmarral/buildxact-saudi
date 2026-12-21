<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\ComputesDiscount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Bill extends Model
{
    use BelongsToCompany, \App\Models\Concerns\RestrictedToUserBranch, ComputesDiscount, \App\Models\Concerns\RecordsChanges;

    public function changeLogMoney(): array
    {
        return ['subtotal', 'discount_total', 'vat_total', 'total'];
    }

    public function changeLogFields(): array
    {
        return [
            'supplier_id' => __('Supplier'), 'bill_date' => __('Bill date'), 'due_date' => __('Due date'), 'supplier_reference' => __('Supplier reference'),
            'subtotal' => __('Subtotal'), 'discount_total' => __('Discount'), 'vat_total' => __('VAT'), 'total' => __('Total'),
            'currency' => __('Currency'), 'exchange_rate' => __('Exchange rate'),
        ];
    }

    /** A bill still in draft is being written, not changed. */
    public function shouldLogChange(): bool
    {
        return $this->getOriginal('status') !== 'draft';
    }

    public function changeLogName(): string
    {
        return (string) $this->bill_number;
    }

    /** Routes by the document's own number, not the internal id — see Invoice::getRouteKeyName(). */
    public function getRouteKeyName(): string
    {
        return 'bill_number';
    }

    protected $fillable = [
        'company_id', 'supplier_id', 'project_id', 'branch_id', 'warehouse_id', 'purchase_order_id', 'created_by', 'bill_number',
        'supplier_reference', 'import_batch_id', 'status', 'bill_date', 'due_date', 'subtotal',
        'discount_total', 'discount_type', 'discount_value', 'vat_total', 'total', 'amount_paid', 'currency', 'exchange_rate', 'notes',
        'stock_received', 'reverse_charge', 'reverse_charge_vat', 'wht_rate_id', 'wht_amount', 'wht_withheld',
        'approved_by', 'approved_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'bill_date' => 'date',
            'due_date' => 'date',
            'stock_received' => 'boolean',
            'reverse_charge' => 'boolean',
            'reverse_charge_vat' => 'decimal:2',
            'wht_amount' => 'decimal:2',
            'wht_withheld' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function whtRate(): BelongsTo
    {
        return $this->belongsTo(WhtRate::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BillItem::class);
    }

    public function billPayments(): HasMany
    {
        return $this->hasMany(BillPayment::class);
    }

    /**
     * Payment Vouchers linked to this bill after the fact — see
     * BillController::linkPayment()/BillPaymentAllocation.
     */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(BillPaymentAllocation::class);
    }

    public function customsDeclarations(): BelongsToMany
    {
        return $this->belongsToMany(CustomsDeclaration::class, 'customs_declaration_bill');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * Whether this user may approve or reject the bill right now: the current
     * approval-chain step's role (or the owner) when a chain applies, the
     * ordinary 'approvals' permission otherwise.
     */
    public function canBeDecidedBy(User $user): bool
    {
        if ($this->status !== 'pending_approval') {
            return false;
        }

        $chain = app(\App\Services\ApprovalChainService::class);
        $step = $chain->currentStep($this);

        return $step ? $chain->canActOn($step, $user) : $user->hasPermission('approvals');
    }

    /** Statuses of a bill that is not in the books: unposted, awaiting approval or voided. */
    public const NOT_POSTED_STATUSES = ['draft', 'pending_approval', 'void'];

    /** Only bills that have been posted (not draft, awaiting approval or void). */
    public function scopeFinalized(Builder $query): Builder
    {
        return $query->whereNotIn($query->qualifyColumn('status'), self::NOT_POSTED_STATUSES);
    }

    public function purchaseReturns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }

    public function subcontractorDeductions(): HasMany
    {
        return $this->hasMany(SubcontractorDeduction::class);
    }

    public function returnedTotal(): float
    {
        // Read the relation when it is already loaded (list screens eager-load
        // it); otherwise ask the database, so a freshly issued return is never
        // missed through a stale copy.
        if ($this->relationLoaded('purchaseReturns')) {
            return (float) $this->purchaseReturns->where('status', 'issued')->sum('total');
        }

        return (float) $this->purchaseReturns()->where('status', 'issued')->sum('total');
    }

    /**
     * Issued subcontractor deductions against this bill — materials the
     * company supplied to the subcontractor, credited against what he is
     * owed. Like a purchase return it debits Accounts Payable the moment it
     * is issued (LedgerPostingService::postSubcontractorDeduction()).
     */
    public function deductedTotal(): float
    {
        if ($this->relationLoaded('subcontractorDeductions')) {
            return (float) $this->subcontractorDeductions->where('status', 'issued')->sum('amount');
        }

        return (float) $this->subcontractorDeductions()->where('status', 'issued')->sum('amount');
    }

    public function remainingReturnableTotal(): float
    {
        return round((float) $this->total - $this->returnedTotal(), 2);
    }

    public function recalculateTotals(): void
    {
        $items = $this->items;

        $this->subtotal = $items->sum(fn ($item) => $item->quantity * $item->unit_price);
        $this->discount_total = $this->computeDiscountTotal($this->subtotal);
        $this->vat_total = $this->discountedVatTotal($this->subtotal, $items->sum('vat_amount'), $this->discount_total);
        $this->total = $this->subtotal - $this->discount_total + $this->vat_total;

        $this->save();
    }

    /**
     * What is still owed to the supplier: the bill, less what was paid and
     * less issued purchase returns and subcontractor deductions — a return debits Accounts Payable the
     * moment it is issued (see LedgerPostingService::postPurchaseReturn()), so
     * the amount owed on the bill drops with it, as Invoice::balanceDue() does
     * for credit notes. Without this the bill, the payables aging and the
     * payment screens kept showing the full amount and let the return be paid
     * out a second time.
     */
    public function balanceDue(): float
    {
        return round((float) $this->total - (float) $this->amount_paid - $this->returnedTotal() - $this->deductedTotal(), 2);
    }

    public function isFullyPaid(): bool
    {
        return $this->balanceDue() <= 0;
    }

    /**
     * The multiplier that turns an amount in this document's own currency
     * into the company's base currency: its booking exchange rate for a
     * foreign-currency document, 1 for one already in the base currency.
     * Pass the base currency when it is already known to avoid loading the
     * company for every document in a list.
     */
    public function rateToBase(?string $baseCurrency = null): float
    {
        $baseCurrency ??= $this->company?->currency;

        if (! $this->currency || $this->currency === $baseCurrency) {
            return 1.0;
        }

        return (float) $this->exchange_rate ?: 1.0;
    }

    public function totalInBase(?string $baseCurrency = null): float
    {
        return round((float) $this->total * $this->rateToBase($baseCurrency), 2);
    }

    public function balanceDueInBase(?string $baseCurrency = null): float
    {
        return round($this->balanceDue() * $this->rateToBase($baseCurrency), 2);
    }

    /**
     * Same reasoning and formula as Invoice::baseCurrencySubtotal() —
     * see its comment. subtotal/vat_total/total are in this bill's own
     * currency; LedgerPostingService converts through exchange_rate the
     * same way before anything reaches a journal line.
     */
    public function baseCurrencySubtotal(): float
    {
        return round((float) $this->subtotal * ((float) $this->exchange_rate ?: 1.0), 2);
    }

    public function baseCurrencyVatTotal(): float
    {
        return round((float) $this->vat_total * ((float) $this->exchange_rate ?: 1.0), 2);
    }

    public function baseCurrencyTotal(): float
    {
        return round((float) $this->total * ((float) $this->exchange_rate ?: 1.0), 2);
    }

    /**
     * "Add a default 'Unpaid' status for new... bills (currently only
     * 'Paid' and 'Partially Paid' exist)" — unlike Invoice, a Bill's own
     * `status` column never tracked payment progress at all (draft/
     * pending_approval/posted/void only); amount_paid/balanceDue() were
     * shown as bare numbers with no status label. Null for a draft/void/
     * pending-approval bill — there's no real payable to speak of until
     * it's actually posted.
     */
    public function paymentStatus(): ?string
    {
        if ($this->status !== 'posted') {
            return null;
        }

        return match (true) {
            (float) $this->amount_paid <= 0.004 && ($this->returnedTotal() + $this->deductedTotal() <= 0.004 || $this->balanceDue() > 0.004) => 'unpaid',
            $this->isFullyPaid() => 'paid',
            default => 'partially_paid',
        };
    }
}
