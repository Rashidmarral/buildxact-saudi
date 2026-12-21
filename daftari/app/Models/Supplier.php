<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBilingualName;
use App\Models\Concerns\HasCustomFields;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Supplier extends Model
{
    use BelongsToCompany, HasBilingualName, HasCustomFields, \App\Models\Concerns\RecordsChanges;

    public function changeLogFields(): array
    {
        return [
            'name' => __('Name'), 'vat_number' => __('VAT number'), 'cr_number' => __('Commercial registration'), 'credit_limit' => __('Credit limit'),
            'payment_terms_days' => __('Payment terms (days)'), 'email' => __('Email'), 'phone' => __('Phone'), 'mobile' => __('Mobile'),
        ];
    }

    public function changeLogMoney(): array
    {
        return ['credit_limit'];
    }

    public const CUSTOM_FIELD_ENTITY_TYPE = 'supplier';

    protected $fillable = [
        'company_id', 'supplier_code', 'type', 'name', 'name_ar', 'contact_name', 'vat_number',
        'cr_number', 'initial_balance', 'initial_balance_date', 'credit_limit', 'payment_terms_days', 'email', 'phone', 'mobile', 'address_line_1',
        'address_line_2', 'district', 'city', 'postal_code', 'additional_number', 'short_address', 'state', 'country', 'notes',
        'is_resident', 'lead_source', 'next_follow_up_date', 'last_contacted_at', 'lock_date',
        // Not set from form input — only ever written by glAccount()
        // itself, below (mirrors BankAccount::account_id).
        'account_id',
    ];

    protected function casts(): array
    {
        return [
            'initial_balance' => 'decimal:2',
            'initial_balance_date' => 'date',
            'credit_limit' => 'decimal:2',
            'payment_terms_days' => 'integer',
            'is_resident' => 'boolean',
            'next_follow_up_date' => 'date',
            'last_contacted_at' => 'datetime',
            'lock_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Supplier $supplier) {
            if (empty($supplier->supplier_code) && $supplier->company_id) {
                $supplier->supplier_code = static::generateCode($supplier->company_id);
            }
        });
    }

    public static function generateCode(int $companyId): string
    {
        do {
            $code = 'SUP-'.random_int(100000, 999999);
        } while (static::withoutGlobalScopes()->where('company_id', $companyId)->where('supplier_code', $code)->exists());

        return $code;
    }

    public function bills(): HasMany
    {
        return $this->hasMany(Bill::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * What is still owed of the carried-forward "Initial balance" after any
     * payment vouchers flagged as settling it. A credit (negative) opening
     * balance is returned unchanged — only a positive one can be paid down.
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(SupplierContact::class);
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(SupplierRating::class);
    }

    /** Average of all ratings across the four criteria (1–5), null when never rated. */
    public function averageRating(): ?float
    {
        $r = $this->relationLoaded('ratings') ? $this->ratings : $this->ratings()->get();

        return $r->isEmpty() ? null : round($r->avg(fn (SupplierRating $x) => $x->average()), 1);
    }

    /** Money paid to this supplier on account that no bill has claimed yet — a debit on their payable, not an expense. */
    public function advancesUnapplied(): float
    {
        return round((float) PaymentVoucher::withoutGlobalScopes()->where('supplier_id', $this->id)
            ->where('is_supplier_advance', true)->whereIn('status', ['issued', 'pending_approval'])
            ->withSum('billPaymentAllocations as allocated_amount', 'amount')->get()
            ->sum(fn (PaymentVoucher $v) => max(0.0, (float) $v->amount - (float) ($v->allocated_amount ?? 0))), 2);
    }

    /** What we currently owe this supplier in base currency: posted bills' unpaid balances plus any unsettled opening balance. */
    public function payableExposure(): float
    {
        $bills = Bill::withoutGlobalScopes()->with('purchaseReturns', 'subcontractorDeductions')->where('supplier_id', $this->id)->where('status', 'posted')->get()
            ->sum(fn (Bill $b) => $b->balanceDue() * ((float) $b->exchange_rate ?: 1.0));

        return round($bills + max(0.0, $this->openingBalanceOutstanding()) - $this->advancesUnapplied(), 2);
    }

    /** A warning (never a block — the supplier's invoice is real either way) when we owe more than their credit limit. */
    public function creditLimitWarning(): ?string
    {
        $limit = (float) $this->credit_limit;

        if ($limit <= 0 || ($exposure = $this->payableExposure()) <= $limit + 0.004) {
            return null;
        }

        return __('Heads up: we now owe :supplier :exposure, over their credit limit of :limit.', [
            'supplier' => $this->name, 'exposure' => number_format($exposure, 2), 'limit' => number_format($limit, 2),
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

    public function openingBalanceSettled(): float
    {
        return (float) PaymentVoucher::withoutGlobalScopes()->where('supplier_id', $this->id)
            ->where('settles_opening_balance', true)->whereIn('status', ['issued', 'pending_approval'])->sum('amount');
    }

    /**
     * The supplier-side mirror of Client::glAccount() — see its
     * docblock. Every bill used to post to the one shared Accounts
     * Payable account regardless of supplier; this gives each supplier
     * its own dedicated ledger line instead, created lazily on first
     * use.
     */
    public function glAccount(): Account
    {
        if ($this->account_id) {
            return $this->account;
        }

        $parent = AccountMapping::resolve($this->company_id, 'ACCOUNTS_PAYABLE');

        if (! $parent) {
            throw new \RuntimeException('Cannot create a supplier ledger account: Accounts Payable is not mapped — contact support.');
        }

        // Account::nextSubAccountCode()'s own "next" computation is a
        // plain MAX(code) with no lock of its own — two suppliers billed
        // for the first time at nearly the same instant could both
        // compute the same next code and race to INSERT it. accounts' own
        // unique(company_id, code) index stops them from both succeeding,
        // but without a lock serializing the two calls, the loser gets a
        // raw QueryException instead of simply receiving the next code
        // after the winner's. Locking the parent (Accounts Payable) row
        // for the duration — same lockForUpdate() pattern as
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

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
    }

    public function customsDeclarations(): HasMany
    {
        return $this->hasMany(CustomsDeclaration::class);
    }

    public function subcontracts(): HasMany
    {
        return $this->hasMany(Subcontract::class);
    }

    public function fullAddress(): string
    {
        return collect([
            $this->address_line_1,
            $this->address_line_2,
            $this->district,
            $this->city,
            $this->state,
            $this->postal_code,
            $this->country,
        ])->filter()->implode(', ');
    }
}
