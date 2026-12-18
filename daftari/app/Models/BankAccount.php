<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class BankAccount extends Model
{
    use BelongsToCompany, \App\Models\Concerns\RecordsChanges;

    public function changeLogMoney(): array
    {
        return ['opening_balance'];
    }

    public function changeLogFields(): array
    {
        return [
            'name' => __('Name'), 'bank_name' => __('Bank'), 'account_holder_name' => __('Account holder'), 'account_number' => __('Account number'),
            'iban' => __('IBAN'), 'type' => __('Type'), 'currency' => __('Currency'), 'opening_balance' => __('Opening balance'),
            'opening_balance_date' => __('Opening balance date'), 'is_active' => __('Active'),
        ];
    }

    public function changeLogMasked(): array
    {
        return ['account_number', 'iban'];
    }

    protected $fillable = [
        'company_id', 'name', 'bank_name', 'account_holder_name', 'account_number', 'iban',
        'bank_phone', 'bank_address', 'type', 'bank_account_type_id', 'opening_balance', 'opening_balance_date',
        'opening_balance_reference', 'currency', 'is_active', 'is_personal', 'personal_owner_name', 'imprest_amount', 'min_balance', 'low_balance_notified_at',
        // Not set from form input (see BankAccountController::validated()) —
        // only ever written by glAccount() itself, below.
        'account_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_personal' => 'boolean',
            'imprest_amount' => 'decimal:2',
            'min_balance' => 'decimal:2',
            'low_balance_notified_at' => 'datetime',
            'opening_balance_date' => 'date',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function bankAccountType(): BelongsTo
    {
        return $this->belongsTo(BankAccountType::class);
    }

    /**
     * What the UI actually shows for this account's type — the company's
     * own custom label when one was chosen, otherwise the plain built-in
     * "Bank"/"Cash". Never affects accounting treatment: that's always
     * driven by the `type` column itself (see glAccount()), which a custom
     * type only ever mirrors, never overrides.
     */
    public function displayTypeLabel(): string
    {
        return $this->bankAccountType?->name ?? ($this->type === 'cash' ? __('Cash') : __('Bank'));
    }

    /**
     * Each real bank/cash account gets its own dedicated ledger line
     * (created on first use, idempotent) instead of every account of the
     * same type sharing one generic "Bank"/"Cash" account — see
     * LedgerPostingService::bankOrCashAccount(). Code is allocated from a
     * reserved sub-range under the matching system parent (1001–1099
     * under Cash 1000, 1101–1149 under Bank 1100 — see
     * Account::nextAvailableCode()).
     */
    public function glAccount(): Account
    {
        if ($this->account_id) {
            return $this->account;
        }

        $isCash = $this->type === 'cash';

        // Account::nextAvailableCode()'s free-slot scan is a plain query
        // with no lock of its own — two bank accounts added at nearly the
        // same instant (two staff each adding one, or two queued jobs)
        // could both read the same "next free code" before either
        // commits, then race to INSERT it. accounts' own
        // unique(company_id, code) index stops them from both succeeding,
        // but without a lock serializing the two calls, the loser gets a
        // raw QueryException instead of simply receiving the next free
        // code after the winner's. There's no single parent account to
        // lock the way Client::glAccount()/Supplier::glAccount() lock
        // their one AR/AP parent (this reserved range spans two system
        // parents, 1000 Cash and 1100 Bank), so the company row itself is
        // the lock anchor — same lockForUpdate() pattern as
        // Company::nextSequenceNumber().
        $account = DB::transaction(function () use ($isCash) {
            Company::query()->whereKey($this->company_id)->lockForUpdate()->first();

            $code = Account::nextAvailableCode($this->company_id, $isCash ? 1001 : 1101, $isCash ? 1099 : 1149);

            if (! $code) {
                throw new \RuntimeException("No free ledger code left for new {$this->type} accounts — contact support.");
            }

            // "why it's showing only one account" (Cash Flow) — every
            // report that groups accounts by category (Trial Balance
            // Detailed, Balance Sheet, Cash Flow) identifies the
            // cash/bank bucket this way, same as Supplier::glAccount()
            // already does for a supplier's own Accounts Payable
            // sub-account. Left unset here before, a per-bank-account
            // ledger line never actually counted as "cash" to any of
            // them — only the generic parent (1000/1100) did, and
            // nothing ever posts to that parent directly.
            $parent = AccountMapping::resolve($this->company_id, $isCash ? 'DEFAULT_CASH' : 'DEFAULT_BANK');

            return Account::create([
                'company_id' => $this->company_id,
                'code' => $code,
                'name' => $this->name,
                'type' => 'asset',
                'category' => $parent?->category ?? 'Cash and cash equivalents',
                'parent_account_id' => $parent?->id,
                'normal_balance' => 'debit',
                'is_system' => false,
            ]);
        });

        $this->update(['account_id' => $account->id]);
        $this->setRelation('account', $account);

        return $account;
    }

    public function receiptVouchers(): HasMany
    {
        return $this->hasMany(ReceiptVoucher::class);
    }

    public function paymentVouchers(): HasMany
    {
        return $this->hasMany(PaymentVoucher::class);
    }

    /**
     * Expenses paid directly out of this account (its "Financial account"
     * chosen as something other than "Unpaid (record as payable)") — a
     * second, voucher-free way real cash leaves an account. Only ones with
     * status 'approved' have actually been posted to the ledger (see
     * ExpenseController::store()/approve()); an expense left unpaid never
     * touches an account until it's later settled by a Payment Voucher.
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(BankReconciliation::class);
    }

    /**
     * Invoice payments recorded against this account (see
     * InvoiceController::storePayment()) — Sales' own money-in record,
     * alongside Receipt Vouchers. A payment recorded before this field
     * existed has no bank_account_id and so was never tied to a specific
     * account, so it can't appear here either.
     */
    public function invoicePayments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
    }

    /**
     * Income recorded directly against this account (see
     * IncomeController) — a voucher-free way real cash arrives, the
     * revenue-side mirror of expenses() above. Uses gross_amount, same
     * reasoning as expenses(): the account actually received the full
     * amount including VAT collected, even though that VAT is a liability
     * (not yet remitted) rather than the company's own money.
     */
    public function incomes(): HasMany
    {
        return $this->hasMany(Income::class);
    }

    /**
     * "i have create some manual entries in journal but there is no
     * transaction or balance shows in bank accounts" — this used to
     * hand-sum one whitelisted transaction type at a time (receipt
     * vouchers, invoice payments, incomes, payment vouchers, expenses,
     * bank transfers), each needing its own line here kept in sync by
     * hand. That list was already stale: it never counted a bill
     * payment, a payroll run settlement, a card/POS settlement, a GL
     * opening balance transfer, or — the reported bug — a manual
     * journal entry, even though every one of those really does post to
     * this account's own dedicated ledger line via
     * LedgerPostingService::bankOrCashAccount(). Summing that ledger
     * line directly instead is both the fix and the only version of
     * this that can't silently fall behind the next transaction type
     * someone adds.
     *
     * Reads account_id directly rather than calling glAccount() (which
     * creates the ledger line on first use) — a bank account nothing
     * has ever posted to yet correctly has no ledger history to sum,
     * and a balance display must never have the side effect of writing
     * a new Account row just by being viewed.
     */
    public function currentBalance(): float
    {
        if (! $this->account_id) {
            return (float) $this->opening_balance;
        }

        $debit = (float) JournalEntryLine::where('account_id', $this->account_id)->sum('debit');
        $credit = (float) JournalEntryLine::where('account_id', $this->account_id)->sum('credit');

        return (float) $this->opening_balance + $debit - $credit;
    }
}
