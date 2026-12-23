<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ReceiptVoucher extends Model
{
    use BelongsToCompany, SoftDeletes;

    /** Routes by the document's own number, not the internal id — see Invoice::getRouteKeyName(). */
    public function getRouteKeyName(): string
    {
        return 'voucher_number';
    }

    protected $fillable = [
        'company_id', 'bank_account_id', 'project_id', 'party_type', 'client_id', 'supplier_id', 'employee_id', 'counter_account_id',
        'invoice_id', 'invoice_payment_id', 'created_by', 'voucher_number', 'date', 'payer_name',
        'party_name_ar', 'party_vat_number', 'party_phone', 'party_email', 'party_address',
        'amount', 'fee_amount', 'method', 'reference', 'notes', 'notes_ar', 'status',
        'approved_by', 'approved_at', 'rejection_reason',
        'cheque_number', 'cheque_date', 'cheque_cleared_at', 'cheque_bounced_at',
        'settles_opening_balance', 'is_customer_deposit', 'is_supplier_refund', 'refunded_advance_id',
    ];

    protected function casts(): array
    {
        return [
            'settles_opening_balance' => 'boolean', 'is_customer_deposit' => 'boolean', 'is_supplier_refund' => 'boolean','date' => 'date', 'approved_at' => 'datetime', 'cheque_date' => 'date', 'cheque_cleared_at' => 'date', 'cheque_bounced_at' => 'date'];
    }

    /** The deposit slip (cash-to-bank transfer) this receipt was banked on, if any. */
    public function deposit(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(BankTransferReceipt::class);
    }

    public function isUnclearedCheque(): bool
    {
        return $this->method === 'cheque' && $this->cheque_cleared_at === null;
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function counterAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counter_account_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function invoicePayment(): BelongsTo
    {
        return $this->belongsTo(InvoicePayment::class);
    }

    /** This voucher's real amount split across more than one invoice — see ReceiptVoucherAllocation's own doc block. Empty for an ordinary single-invoice (or no-invoice) voucher. */
    public function allocations(): HasMany
    {
        return $this->hasMany(ReceiptVoucherAllocation::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * What the "For" line on the printed voucher falls back to when no
     * one typed a description — the linked invoice's number and item
     * descriptions (what was actually sold), so the voucher never prints
     * blank just because nobody filled in the optional notes field.
     */
    public function defaultPurpose(): ?string
    {
        if (! $this->invoice) {
            return null;
        }

        $items = $this->invoice->items->pluck('description')->filter()->implode(', ');

        return __('Invoice :number', ['number' => $this->invoice->invoice_number]).($items ? ' — '.$items : '');
    }

    public function depositApplications(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(CustomerDepositApplication::class);
    }

    /** What is still unapplied on a customer deposit. */
    /**
     * What is still unapplied on this deposit: its amount less what was applied
     * to invoices and less what was handed back to the customer. A refund that
     * is waiting for approval already counts, so two of them can't both claim
     * the same money.
     *
     * @param  int|null  $ignoreRefundId  a refund voucher to leave out — the one being edited or approved.
     */
    public function depositRemaining(?int $ignoreRefundId = null): float
    {
        return round((float) $this->amount - (float) $this->depositApplications()->sum('amount') - $this->depositRefunded($ignoreRefundId), 2);
    }

    /** Refunds paid back against this deposit. $postedOnly leaves out those still awaiting approval. */
    public function depositRefunded(?int $ignoreRefundId = null, bool $postedOnly = false): float
    {
        return (float) PaymentVoucher::withoutGlobalScopes()->where('refunded_deposit_id', $this->id)
            ->whereIn('status', $postedOnly ? ['issued'] : ['issued', 'pending_approval'])
            ->when($ignoreRefundId, fn ($q) => $q->where('id', '!=', $ignoreRefundId))
            ->sum('amount');
    }
}
