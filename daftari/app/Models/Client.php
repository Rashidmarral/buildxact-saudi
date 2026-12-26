<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBilingualName;
use App\Models\Concerns\HasCustomFields;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Client extends Model
{
    use BelongsToCompany, HasBilingualName, HasCustomFields, \App\Models\Concerns\RecordsChanges;

    public function changeLogFields(): array
    {
        return [
            'name' => __('Name'), 'vat_number' => __('VAT number'), 'cr_number' => __('Commercial registration'), 'credit_limit' => __('Credit limit'),
            'payment_terms_days' => __('Payment terms (days)'), 'credit_hold' => __('On credit hold'), 'default_vat_rate' => __('Default VAT rate'),
            'default_discount_percent' => __('Default discount (%)'), 'email' => __('Email'), 'phone' => __('Phone'), 'mobile' => __('Mobile'),
        ];
    }

    public function changeLogMoney(): array
    {
        return ['credit_limit'];
    }

    public const CUSTOM_FIELD_ENTITY_TYPE = 'client';

    /**
     * A client record doubles as a sales pipeline card when a stage is
     * set — the same record a prospect gets invoiced on once they convert,
     * rather than a separate lead entity that would need its own
     * conversion flow. 'won' and 'lost' are terminal; everything else is
     * still an open deal (see isInOpenPipeline()).
     */
    public const PIPELINE_STAGES = ['prospect', 'contacted', 'qualified', 'negotiating', 'won', 'lost'];

    public const OPEN_PIPELINE_STAGES = ['prospect', 'contacted', 'qualified', 'negotiating'];

    public const VAT_TREATMENTS = [
        'standard' => 'Standard (15% or the line rate)',
        TaxRate::TYPE_ZERO_RATED => 'Zero-rated (e.g. exports)',
        TaxRate::TYPE_EXEMPT => 'Exempt',
        TaxRate::TYPE_NOT_SUBJECT => 'Outside the scope of VAT',
    ];

    /** True when every sale to this client is zero-rated, exempt or outside VAT. */
    public function hasFixedVatTreatment(): bool
    {
        return in_array($this->vat_treatment, [TaxRate::TYPE_ZERO_RATED, TaxRate::TYPE_EXEMPT, TaxRate::TYPE_NOT_SUBJECT], true);
    }

    public const DOCUMENT_LANGUAGES = ['bilingual', 'arabic_only', 'english_only'];

    protected $fillable = [
        'company_id', 'client_code', 'type', 'name', 'name_ar', 'contact_name',
        'document_language', 'invoice_template_id', 'quotation_template_id', 'is_vat_registered', 'default_vat_rate', 'alert_note', 'default_discount_percent', 'vat_treatment', 'vat_exemption_reason_code', 'vat_exemption_reason_text', 'vat_exemption_certificate', 'vat_number', 'cr_number', 'additional_id_type',
        'additional_id_number', 'initial_balance', 'initial_balance_date', 'payment_terms_days', 'credit_limit', 'price_list_id', 'email', 'phone', 'mobile',
        'street_name', 'building_number', 'district', 'city', 'state', 'country',
        'postal_code', 'additional_number', 'short_address', 'notes',
        'lead_source', 'next_follow_up_date', 'last_contacted_at', 'pipeline_stage', 'lost_reason',
        'platform_billed_company_id',
        'credit_hold', 'credit_hold_reason', 'lock_date',
        // Not set from form input — only ever written by glAccount()
        // itself, below (mirrors BankAccount::account_id).
        'account_id',
    ];

    protected function casts(): array
    {
        return [
            'is_vat_registered' => 'boolean',
            'default_vat_rate' => 'decimal:2',
            'default_discount_percent' => 'decimal:2',
            'initial_balance' => 'decimal:2',
            'initial_balance_date' => 'date',
            'payment_terms_days' => 'integer',
            'credit_limit' => 'decimal:2',
            'next_follow_up_date' => 'date',
            'last_contacted_at' => 'datetime',
            'credit_hold' => 'boolean',
            'lock_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Client $client) {
            if (empty($client->client_code) && $client->company_id) {
                $client->client_code = static::generateClientCode($client->company_id);
            }
        });
    }

    public static function generateClientCode(int $companyId): string
    {
        do {
            $code = 'CLI-'.random_int(100000, 999999);
        } while (static::withoutGlobalScopes()->where('company_id', $companyId)->where('client_code', $code)->exists());

        return $code;
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * What is still owed of the carried-forward "Initial balance" after any
     * receipt vouchers flagged as settling it. A credit (negative) opening
     * balance is returned unchanged — only a positive one can be paid down.
     */
    /**
     * What this client currently owes, in the company's base currency:
     * the unpaid balance of every sent invoice plus any unsettled opening
     * balance. Drafts, cancelled and not-yet-approved invoices are not
     * receivables yet. $except leaves one invoice out (the one being
     * checked, so it isn't counted twice).
     */
    public function receivableExposure(?Invoice $except = null): float
    {
        $total = $this->invoices()
            ->whereNotIn('status', ['draft', 'cancelled', 'pending_approval'])
            ->when($except, fn ($q) => $q->where('id', '!=', $except->id))
            ->get()
            ->sum(fn (Invoice $i) => $i->balanceDue() * ((float) $i->exchange_rate ?: 1.0));

        return round($total + max(0.0, $this->openingBalanceOutstanding()) - $this->customerDepositsTotal(), 2);
    }

    /**
     * Why this client may not be sent $invoice, or null when it may: a
     * manual credit hold, or a credit limit that sending it would breach.
     */
    public function creditBlockReason(Invoice $invoice): ?string
    {
        if ($this->credit_hold) {
            return __('This client is on credit hold and cannot be sent new invoices (:reason). Release the hold on the client record first.', ['reason' => $this->credit_hold_reason ?: __('no reason given')]);
        }

        $limit = (float) $this->credit_limit;

        if ($limit <= 0) {
            return null;
        }

        $exposure = $this->receivableExposure($invoice);
        $newBalance = round($exposure + $invoice->baseCurrencyTotal(), 2);

        if ($newBalance <= $limit + 0.004) {
            return null;
        }

        return __('Sending this invoice would take :client to :balance, over their credit limit of :limit (currently owes :exposure). Collect payment or raise the limit on the client record first.', [
            'client' => $this->name, 'balance' => number_format($newBalance, 2), 'limit' => number_format($limit, 2), 'exposure' => number_format($exposure, 2),
        ]);
    }

    public function openingBalanceOutstanding(): float
    {
        $initial = (float) $this->initial_balance;

        if ($initial <= 0) {
            return $initial;
        }

        return max(0.0, round($initial - $this->openingBalanceSettled(), 2));
    }

    /** Money received from this client on account that no invoice has claimed — a credit on their receivable, not income. */
    public function customerDepositsTotal(): float
    {
        $vouchers = ReceiptVoucher::withoutGlobalScopes()->where('client_id', $this->id)
            ->where('is_customer_deposit', true)->whereIn('status', ['issued', 'pending_approval']);
        $applied = CustomerDepositApplication::withoutGlobalScopes()
            ->whereIn('receipt_voucher_id', (clone $vouchers)->select('id'))->sum('amount');
        $refunded = PaymentVoucher::withoutGlobalScopes()
            ->whereIn('refunded_deposit_id', (clone $vouchers)->select('id'))
            ->whereIn('status', ['issued', 'pending_approval'])->sum('amount');

        return round((float) $vouchers->sum('amount') - (float) $applied - (float) $refunded, 2);
    }

    public function openingBalanceSettled(): float
    {
        return (float) ReceiptVoucher::withoutGlobalScopes()->where('client_id', $this->id)
            ->where('settles_opening_balance', true)->whereIn('status', ['issued', 'pending_approval'])->sum('amount');
    }

    /**
     * "Update the Customer and Supplier creation logic. When a new
     * Customer/Supplier is created, the system must automatically
     * generate a sub-account in the Chart of Accounts (e.g.
     * 1200-001 Customer Name)" — every invoice used to post to the one
     * shared Accounts Receivable account regardless of client, so the
     * Chart of Accounts/General Ledger couldn't be drilled into per
     * customer. Mirrors BankAccount::glAccount() — created lazily on
     * first use (idempotent) rather than at Client creation, so a
     * client that's never actually been invoiced never grows a ledger
     * row, and a client created before this feature existed still gets
     * one the first time it's needed. Inherits Accounts Receivable's own
     * `category` so it still groups correctly in a report like the
     * grouped Trial Balance, which reads that column directly rather
     * than re-deriving it from the code.
     */
    public function glAccount(): Account
    {
        if ($this->account_id) {
            return $this->account;
        }

        $parent = AccountMapping::resolve($this->company_id, 'ACCOUNTS_RECEIVABLE');

        if (! $parent) {
            throw new \RuntimeException('Cannot create a customer ledger account: Accounts Receivable is not mapped — contact support.');
        }

        // Account::nextSubAccountCode()'s own "next" computation is a
        // plain MAX(code) with no lock of its own — two clients billed for
        // the first time at nearly the same instant could both compute
        // the same next code and race to INSERT it. accounts' own
        // unique(company_id, code) index stops them from both succeeding,
        // but without a lock serializing the two calls, the loser gets a
        // raw QueryException instead of simply receiving the next code
        // after the winner's. Locking the parent (Accounts Receivable)
        // row for the duration — same lockForUpdate() pattern as
        // Company::nextSequenceNumber() — makes every concurrent
        // glAccount() call for this company queue up safely instead.
        $account = DB::transaction(function () use ($parent) {
            Account::withoutGlobalScope('company')->whereKey($parent->id)->lockForUpdate()->first();

            return Account::create([
                'company_id' => $this->company_id,
                'code' => Account::nextSubAccountCode($this->company_id, $parent->code),
                'name' => $this->name,
                'type' => $parent->type,
                'category' => $parent->category,
                'parent_account_id' => $parent->id,
                'normal_balance' => $parent->normal_balance,
                'is_system' => false,
            ]);
        });

        $this->update(['account_id' => $account->id]);
        $this->setRelation('account', $account);

        return $account;
    }

    public function collectionNotes(): HasMany
    {
        return $this->hasMany(CollectionNote::class)->latest();
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(ClientContact::class);
    }

    public function fullAddress(): string
    {
        return collect([
            $this->building_number,
            $this->street_name,
            $this->district,
            $this->city,
            $this->state,
            $this->postal_code,
            $this->country,
        ])->filter()->implode(', ');
    }

    public function isInOpenPipeline(): bool
    {
        return in_array($this->pipeline_stage, self::OPEN_PIPELINE_STAGES, true);
    }
}
