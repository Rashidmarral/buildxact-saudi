<?php

namespace App\Services\Accounting;

use App\Exceptions\PeriodLockedException;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountMappingBranchOverride;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\Bill;
use App\Models\BillPayment;
use App\Models\CardSettlement;
use App\Models\Client;
use App\Models\Company;
use App\Models\CostCenterLink;
use App\Models\CreditNote;
use App\Models\CustomsDeclaration;
use App\Models\DebitNote;
use App\Models\EndOfServiceSettlement;
use App\Models\Expense;
use App\Models\Income;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PaymentMode;
use App\Models\PaymentVoucher;
use App\Models\PayrollRun;
use App\Models\PosSale;
use App\Models\ProjectCost;
use App\Models\ProjectMaterialIssue;
use App\Models\PurchaseReturn;
use App\Models\ReceiptVoucher;
use App\Models\StockAdjustment;
use App\Models\SubcontractorDeduction;
use App\Models\Supplier;
use App\Models\VatReturnPeriod;
use App\Models\VatReturnPeriodPayment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The double-entry posting engine. Every real business event that moves
 * money or inventory goes through post() with a balanced set of lines —
 * nothing here is decorative bookkeeping, unbalanced entries are rejected.
 */
class LedgerPostingService
{
    private const TOLERANCE = 0.01;

    /**
     * @param  array<int, array{account_id:int, debit?:float, credit?:float, memo?:string}>  $lines
     */
    public function post(Company $company, string $sourceType, int $sourceId, string $description, \DateTimeInterface $date, array $lines): ?JournalEntry
    {
        $lines = $this->quantizeLines($lines, $sourceType, $sourceId);
        $lines = $this->redirectRetiredAccounts($lines, $sourceType);

        if (empty($lines)) {
            return null;
        }

        if ($this->alreadyPosted($company, $sourceType, $sourceId)) {
            return null;
        }

        if ($company->accounting_lock_date && Carbon::parse($date)->startOfDay()->lte($company->accounting_lock_date)) {
            throw new PeriodLockedException(__('The books are locked through :date — this transaction falls inside a closed period and cannot be posted. Move the lock date forward in Settings to reopen it.', ['date' => $company->accounting_lock_date->format('Y-m-d')]));
        }

        $this->guardAgainstStaffLock($company, $date);

        $this->guardAgainstPartyLock($sourceType, $sourceId, $date);

        $this->guardAgainstFiledVatPeriod($company, $sourceType, $date, $lines);

        $totalDebit = round(array_sum(array_map(fn ($l) => (float) ($l['debit'] ?? 0), $lines)), 2);
        $totalCredit = round(array_sum(array_map(fn ($l) => (float) ($l['credit'] ?? 0), $lines)), 2);

        if (abs($totalDebit - $totalCredit) > self::TOLERANCE) {
            throw new InvalidArgumentException("Unbalanced journal entry for {$sourceType}#{$sourceId}: debit {$totalDebit} != credit {$totalCredit}");
        }

        // Audit finding GL-01: alreadyPosted() above is an unlocked read —
        // two concurrent callers for the same source event could both
        // pass it before either's transaction commits. The database-level
        // unique index on (company_id, source_type, source_id)
        // (migration 2026_10_25_040000) is what actually closes that
        // race; a losing concurrent writer hits it here and is treated
        // exactly like the sequential-duplicate case above — an idempotent
        // no-op, not an error the caller needs to handle specially.
        try {
            return DB::transaction(function () use ($company, $sourceType, $sourceId, $description, $date, $lines) {
                $entry = JournalEntry::create([
                    'company_id' => $company->id,
                    'entry_number' => $company->nextJournalNumber(),
                    'entry_date' => $date,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'description' => $description,
                    'created_by' => Auth::id(),
                ]);

                foreach ($lines as $line) {
                    $entry->lines()->create([
                        'account_id' => $line['account_id'],
                        'debit' => $line['debit'] ?? 0,
                        'credit' => $line['credit'] ?? 0,
                        'memo' => $line['memo'] ?? null,
                        'cost_center_id' => $line['cost_center_id'] ?? null,
                    ]);
                }

                return $entry;
            });
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'journal_entries_source_unique')) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * A user-authored journal entry with no originating business document
     * — an adjustment, accrual, correction, or opening balance the rest of
     * the ledger posting engine has no automatic path for. Unlike post(),
     * there's no natural source record to key idempotency off of, so this
     * self-assigns source_id = the entry's own id once it exists (source_
     * type stays 'manual'), which also makes every manual entry naturally
     * unique and immediately reversible via reverse('manual', $entry->id).
     *
     * @param  array<int, array{account_id:int, debit?:float, credit?:float, memo?:string}>  $lines
     */
    public function postManual(Company $company, string $description, \DateTimeInterface $date, array $lines, ?\DateTimeInterface $autoReverseOn = null): JournalEntry
    {
        $lines = $this->quantizeLines($lines);
        $lines = $this->redirectRetiredAccounts($lines, 'manual');

        if (count($lines) < 2) {
            throw new InvalidArgumentException('A manual journal entry needs at least two lines.');
        }

        if ($company->accounting_lock_date && Carbon::parse($date)->startOfDay()->lte($company->accounting_lock_date)) {
            throw new PeriodLockedException(__('The books are locked through :date — this transaction falls inside a closed period and cannot be posted. Move the lock date forward in Settings to reopen it.', ['date' => $company->accounting_lock_date->format('Y-m-d')]));
        }

        $this->guardAgainstStaffLock($company, $date);

        $this->guardAgainstFiledVatPeriod($company, 'manual', $date, $lines);

        if ($autoReverseOn && Carbon::parse($autoReverseOn)->startOfDay()->lte(Carbon::parse($date)->startOfDay())) {
            throw new InvalidArgumentException(__('The auto-reverse date must be after the entry date.'));
        }

        $totalDebit = round(array_sum(array_map(fn ($l) => (float) ($l['debit'] ?? 0), $lines)), 2);
        $totalCredit = round(array_sum(array_map(fn ($l) => (float) ($l['credit'] ?? 0), $lines)), 2);

        if (abs($totalDebit - $totalCredit) > self::TOLERANCE) {
            throw new InvalidArgumentException("Unbalanced manual journal entry: debit {$totalDebit} != credit {$totalCredit}");
        }

        return DB::transaction(function () use ($company, $description, $date, $lines, $autoReverseOn) {
            $entry = JournalEntry::create([
                'company_id' => $company->id,
                'entry_number' => $company->nextJournalNumber(),
                'entry_date' => $date,
                'auto_reverse_on' => $autoReverseOn,
                'source_type' => 'manual',
                'source_id' => 0,
                'description' => $description,
                'created_by' => Auth::id(),
            ]);

            $entry->update(['source_id' => $entry->id]);

            foreach ($lines as $line) {
                $entry->lines()->create([
                    'account_id' => $line['account_id'],
                    'debit' => $line['debit'] ?? 0,
                    'credit' => $line['credit'] ?? 0,
                    'memo' => $line['memo'] ?? null,
                    'cost_center_id' => $line['cost_center_id'] ?? null,
                ]);
            }

            return $entry;
        });
    }

    /**
     * Bad-debt write-off: Dr the chosen expense account / Cr the client's
     * receivable, for the written-off amount in base currency.
     */
    public function postInvoiceWriteOff(\App\Models\InvoiceWriteOff $writeOff): ?JournalEntry
    {
        $invoice = $writeOff->invoice()->with('client', 'company')->first();
        $company = $invoice->company;
        $ar = $this->receivableAccount($company, $invoice->client, $invoice->branch_id);
        $this->requireAccounts(['ACCOUNTS_RECEIVABLE' => $ar], 'bad debt write-off');
        $base = round((float) $writeOff->amount * ((float) $invoice->exchange_rate ?: 1.0), 2);
        $memo = __('Bad debt write-off — invoice :number', ['number' => $invoice->invoice_number]);

        return $this->post($company, 'invoice_write_off', $writeOff->id, $memo, $writeOff->written_off_on, [
            ['account_id' => $writeOff->expense_account_id, 'debit' => $base, 'credit' => 0, 'memo' => $memo],
            ['account_id' => $ar->id, 'debit' => 0, 'credit' => $base, 'memo' => $memo],
        ]);
    }

    /**
     * Posts a mirrored reversing entry for a void/cancel action. Safe to
     * call even if nothing was posted originally (returns null).
     */
    public function reverse(Company $company, string $sourceType, int $sourceId, string $description, ?\DateTimeInterface $date = null): ?JournalEntry
    {
        $original = JournalEntry::where('company_id', $company->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->with('lines')
            ->first();

        if (! $original || $this->alreadyPosted($company, $sourceType.'_reversal', $sourceId)) {
            return null;
        }

        $this->guardAgainstReconciled($original);
        $this->guardAgainstAppliedToBills($original);

        $lines = $original->lines->map(fn ($line) => [
            'account_id' => $line->account_id,
            'debit' => $line->credit,
            'credit' => $line->debit,
            'memo' => $line->memo,
            'cost_center_id' => $line->cost_center_id,
        ])->all();

        return $this->post($company, $sourceType.'_reversal', $sourceId, $description, $date ?? now(), $lines);
    }

    /**
     * Removes the journal entry (and lines) for a source outright — used
     * when a record is edited in place and needs its posting rebuilt from
     * scratch, as opposed to reverse() which preserves both entries as an
     * audit trail for a genuine cancellation/void.
     */
    public function deletePosting(Company $company, string $sourceType, int $sourceId): void
    {
        $entries = JournalEntry::where('company_id', $company->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->get();

        // Every entry is checked before the first is touched, so a refusal
        // never leaves a source half deleted.
        $entries->each(fn (JournalEntry $entry) => $this->guardAgainstReconciled($entry));
        $entries->each(fn (JournalEntry $entry) => $this->guardAgainstAppliedToBills($entry));

        $entries->each(function (JournalEntry $entry) {
            $this->auditDeletedEntry($entry);
            $entry->lines()->delete();
            $entry->delete();
        });
    }

    /**
     * An entry with a line matched to a COMPLETED bank reconciliation has been
     * agreed with the bank statement: reversing or rebuilding it would leave a
     * reconciliation that still says "done" over books that no longer agree with
     * it. Those changes wait until the reconciliation is reopened. A match in a
     * reconciliation still being worked on is simply released, so it no longer
     * points at a line that is about to go.
     *
     * This is the one choke point every reversal and rebuild passes through, so
     * it covers every caller at once — loans, VAT payments, card settlements,
     * customs, gift cards, asset disposals, contra settlements — not only the
     * documents whose controllers check for a match themselves.
     */
    /**
     * A bill that was settled against a debit on this entry ("Apply supplier
     * balance") relies on that debit being there. Reversing or rebuilding the
     * entry underneath it would leave the bill showing as paid by money that is
     * no longer on the supplier's account, so it is refused until the bill's
     * payment is removed.
     */
    private function guardAgainstAppliedToBills(JournalEntry $entry): void
    {
        $lineIds = $entry->relationLoaded('lines') ? $entry->lines->pluck('id')->all() : $entry->lines()->pluck('id')->all();

        if ($lineIds === []) {
            return;
        }

        $application = \App\Models\BillJournalApplication::withoutGlobalScopes()->whereIn('journal_entry_line_id', $lineIds)->with('bill')->first();

        if ($application) {
            throw new \App\Exceptions\JournalAppliedToBillException(__('Journal entry :entry cannot be reversed or changed: a debit on it has been applied to bill :bill. Remove that payment from the bill first.', [
                'entry' => $entry->entry_number, 'bill' => $application->bill?->bill_number ?? '#'.$application->bill_id,
            ]));
        }

        // The same for an invoice settled against a credit on this entry ("Apply customer balance").
        $invoiceApplication = \App\Models\InvoiceJournalApplication::withoutGlobalScopes()->whereIn('journal_entry_line_id', $lineIds)->with('invoice')->first();

        if ($invoiceApplication) {
            throw new \App\Exceptions\JournalAppliedToInvoiceException(__('Journal entry :entry cannot be reversed or changed: a credit on it has been applied to invoice :invoice. Remove that payment from the invoice first.', [
                'entry' => $entry->entry_number, 'invoice' => $invoiceApplication->invoice?->invoice_number ?? '#'.$invoiceApplication->invoice_id,
            ]));
        }
    }

    private function guardAgainstReconciled(JournalEntry $entry): void
    {
        $lineIds = $entry->relationLoaded('lines') ? $entry->lines->pluck('id')->all() : $entry->lines()->pluck('id')->all();

        if ($lineIds === []) {
            return;
        }

        if ($message = \App\Support\ReconciledGuard::error('journal_entry_line', $lineIds)) {
            throw new \App\Exceptions\ReconciliationLockedException($message);
        }

        \App\Support\ReconciledGuard::release('journal_entry_line', $lineIds);
    }

    /**
     * External accounts review finding (EX-16/EX-17): every posting this
     * method deletes — which is every edit-then-repost, void, and
     * reversal, since they all route through here — simply vanished from
     * journal_entries with no trace, leaving an unexplained gap in the
     * entry-number sequence the next GL export could never account for.
     * This is the one choke point every deletion passes through, so
     * logging it here (to the same Activity Log every other delete
     * already reports to) covers every caller at once, going forward.
     */
    private function auditDeletedEntry(JournalEntry $entry): void
    {
        $lines = $entry->lines()->with('account')->get()->map(fn ($line) => [
            'account' => $line->account ? "{$line->account->code} {$line->account->name}" : null,
            'debit' => (float) $line->debit,
            'credit' => (float) $line->credit,
        ])->all();

        AuditLog::record(
            'journal_entry.delete',
            $entry,
            __(':number dated :date (:source): :description', [
                'number' => $entry->entry_number,
                'date' => $entry->entry_date->toDateString(),
                'source' => $entry->source_type,
                'description' => $entry->description,
            ]),
            old: [
                'entry_number' => $entry->entry_number,
                'entry_date' => $entry->entry_date->toDateString(),
                'source_type' => $entry->source_type,
                'source_id' => $entry->source_id,
                'description' => $entry->description,
                'lines' => $lines,
            ],
        );
    }

    /**
     * Audit finding GL-02: the balance check used to sum raw, unrounded
     * line amounts and round only the two totals — but every line is
     * independently rounded again when it lands in a decimal(14,2)
     * column. Those two roundings can disagree: three debit lines of
     * 0.004 plus one credit line of 0.012 pass the old aggregate
     * 0.01-tolerance check (both totals round to 0.01), but each 0.004
     * line stores as 0.00 (rounds down), landing 0.00 debit against 0.01
     * credit — an unbalanced entry actually persisted. Quantizing every
     * line to the same 2-decimal-place scale the database column
     * actually stores, before any summing happens, makes the validated
     * total and the stored total the same number by construction. Also
     * drops any line where quantization leaves both sides at zero, and
     * rejects a line carrying both a debit and a credit (never a valid
     * double-entry line, and ambiguous for which side quantization
     * rounding should apply to).
     *
     * @param  array<int, array{account_id:int, debit?:float, credit?:float, memo?:string}>  $lines
     * @return array<int, array{account_id:int, debit?:float, credit?:float, memo?:string}>
     */
    private function quantizeLines(array $lines, ?string $sourceType = null, ?int $sourceId = null): array
    {
        $quantized = [];

        foreach ($lines as $line) {
            $debit = round((float) ($line['debit'] ?? 0), 2);
            $credit = round((float) ($line['credit'] ?? 0), 2);

            if ($debit > 0 && $credit > 0) {
                $label = $sourceType ? "{$sourceType}#{$sourceId}" : 'manual entry';

                throw new InvalidArgumentException("A single journal line cannot carry both a debit and a credit ({$label}).");
            }

            if ($debit <= 0 && $credit <= 0) {
                continue;
            }

            $line['debit'] = $debit;
            $line['credit'] = $credit;
            $quantized[] = $line;
        }

        return $quantized;
    }

    /**
     * Account Merge & Retirement: nothing new may post to a retired/merged
     * account. A line aimed at an account that was merged into another (a
     * stale reference — e.g. cancelling an old invoice whose customer
     * sub-account was later merged) is quietly redirected to the account it
     * was merged into; one aimed at a plainly retired account is refused.
     * The merge/reversal journals themselves are exempt — they must touch
     * the source accounts to zero them out / restore them.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function redirectRetiredAccounts(array $lines, string $sourceType): array
    {
        if (in_array($sourceType, AccountRetirementService::EXEMPT_SOURCE_TYPES, true) || empty($lines)) {
            return $lines;
        }

        $closed = Account::withoutGlobalScopes()->whereIn('id', array_unique(array_column($lines, 'account_id')))
            ->where('is_postable', false)->get()->keyBy('id');

        if ($closed->isEmpty()) {
            return $lines;
        }

        foreach ($lines as &$line) {
            $account = $closed->get($line['account_id']);
            if (! $account) {
                continue;
            }
            $hops = 0;
            while ($account && ! $account->is_postable && $account->merged_into_account_id && $hops++ < 10) {
                $account = Account::withoutGlobalScopes()->find($account->merged_into_account_id);
            }
            if (! $account || ! $account->is_postable) {
                $shown = $account ?? $closed->get($line['account_id']);
                throw new InvalidArgumentException(__('Account :code — :name has been retired and can no longer be posted to.', ['code' => $shown->code, 'name' => $shown->name]));
            }
            $line['account_id'] = $account->id;
        }

        return $lines;
    }

    private function alreadyPosted(Company $company, string $sourceType, int $sourceId): bool
    {
        return JournalEntry::where('company_id', $company->id)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->exists();
    }

    private function account(Company $company, string $key, ?int $branchId = null): ?Account
    {
        return AccountMapping::resolve($company->id, $key, $branchId);
    }

    /**
     * A VAT return period recorded as filed has already been submitted to
     * ZATCA. A document with VAT dated inside it would silently change the
     * figures that return was built from, so the company chooses what
     * happens (vat_filed_period_policy): 'warn' (default) posts it and
     * shows a warning, 'block' refuses it, 'off' does nothing.
     *
     * Only an entry that actually moves a VAT account is affected — an
     * ordinary payment or a no-VAT sale dated in the same period is not.
     * The entries the VAT return itself creates (netting, SADAD payment)
     * are exempt, and so is a void: a reversal is dated today, so the
     * correction lands in the current period and the filed return stays as
     * it was submitted.
     */
    private function guardAgainstFiledVatPeriod(Company $company, string $sourceType, \DateTimeInterface $date, array $lines): void
    {
        $policy = $company->vat_filed_period_policy ?? 'warn';

        if ($policy === 'off' || str_starts_with($sourceType, 'vat_return')) {
            return;
        }

        $day = Carbon::parse($date)->toDateString();

        $filed = VatReturnPeriod::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereDate('period_start', '<=', $day)
            ->whereDate('period_end', '>=', $day)
            ->first();

        if (! $filed) {
            return;
        }

        $vatAccountIds = $this->vatAccountIds($company);

        $touchesVat = collect($lines)->contains(fn ($l) => in_array((int) $l['account_id'], $vatAccountIds, true)
            && (abs((float) ($l['debit'] ?? 0)) > self::TOLERANCE || abs((float) ($l['credit'] ?? 0)) > self::TOLERANCE));

        if (! $touchesVat) {
            return;
        }

        $message = __('This is dated :date, inside the VAT return period :from to :to that was already filed. Posting it changes a return you submitted — date it in the current period instead, or record a correction there.', [
            'date' => $day,
            'from' => $filed->period_start->format('Y-m-d'),
            'to' => $filed->period_end->format('Y-m-d'),
        ]);

        if ($policy === 'block') {
            throw new PeriodLockedException($message);
        }

        if (request()->hasSession()) {
            request()->session()->flash('warning', $message);
        }
    }

    /**
     * @return array<int, int> the company's VAT input and output account ids,
     *                         including any branch-specific overrides.
     */
    private function vatAccountIds(Company $company): array
    {
        $keys = ['VAT_INPUT', 'VAT_INPUT_IMPORTS', 'VAT_OUTPUT', 'VAT_OUTPUT_RCM'];

        $ids = AccountMapping::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereIn('key', $keys)
            ->pluck('account_id');

        $overrides = AccountMappingBranchOverride::withoutGlobalScope('company')
            ->where('company_id', $company->id)
            ->whereIn('key', $keys)
            ->pluck('account_id');

        return $ids->merge($overrides)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * "Period locking with role-tiered override" — a second, independent
     * lock date, checked only AFTER the hard accounting_lock_date above
     * has already let the posting through. accounting_lock_date still
     * blocks absolutely everyone with no exception (unchanged — see
     * AccountingPeriodLockTest, which deliberately asserts this even for
     * the owner); staff_lock_date is new and additive, and only ever
     * blocks a user who does NOT hold the 'settings' permission (the
     * same permission already required to move either lock date in the
     * first place — see ApprovalSettingsController). A company that never
     * sets staff_lock_date sees no change at all. No signed-in user at
     * all (a scheduled command, a seeder) is never exempted here — there
     * is no one to hold an override permission, so this never loosens
     * what an automated process could already post.
     */
    private function guardAgainstStaffLock(Company $company, \DateTimeInterface $date): void
    {
        if (! $company->staff_lock_date || Carbon::parse($date)->startOfDay()->gt($company->staff_lock_date)) {
            return;
        }

        if (Auth::user()?->hasPermission('settings')) {
            return;
        }

        throw new PeriodLockedException(__('The books are locked for your role through :date — ask an accountant or admin to post this for you.', [
            'date' => $company->staff_lock_date->format('Y-m-d'),
        ]));
    }

    /**
     * "app have an ability to close records of supplier and client on
     * monthly/quarterly basis" (task #158) — a per-party mirror of the
     * company-wide accounting_lock_date check above: resolves the
     * client/supplier a given source document belongs to (stripping any
     * '_reversal' suffix first, so a reversal is governed by the same
     * party lock as the original posting) and blocks it if that party's
     * own lock_date covers the entry's date. Source types with no
     * client/supplier concept (manual, payroll, pos settlement, bank
     * transfer, etc.) simply resolve to no party and are never blocked
     * here.
     */
    private function guardAgainstPartyLock(string $sourceType, int $sourceId, \DateTimeInterface $date): void
    {
        $party = $this->resolveLockableParty($sourceType, $sourceId);

        if (! $party || ! $party->lock_date || Carbon::parse($date)->startOfDay()->gt($party->lock_date)) {
            return;
        }

        $label = $party instanceof Supplier ? __('supplier') : __('client');

        throw new PeriodLockedException(__("This :partyType's records are locked through :date — this transaction falls inside their closed period and cannot be posted. Reopen their period first.", [
            'partyType' => $label,
            'date' => $party->lock_date->format('Y-m-d'),
        ]));
    }

    private function resolveLockableParty(string $sourceType, int $sourceId): Client|Supplier|null
    {
        $baseType = str_ends_with($sourceType, '_reversal') ? substr($sourceType, 0, -9) : $sourceType;

        return match ($baseType) {
            'invoice' => Invoice::find($sourceId)?->client,
            'credit_note' => CreditNote::find($sourceId)?->client,
            'debit_note' => DebitNote::find($sourceId)?->client,
            'invoice_payment' => InvoicePayment::find($sourceId)?->invoice?->client,
            'pos_sale' => PosSale::find($sourceId)?->client,
            'bill' => Bill::find($sourceId)?->supplier,
            'bill_payment' => BillPayment::find($sourceId)?->bill?->supplier,
            'purchase_return' => PurchaseReturn::find($sourceId)?->supplier,
            'receipt_voucher' => ($voucher = ReceiptVoucher::find($sourceId)) ? ($voucher->client ?? $voucher->supplier) : null,
            'payment_voucher' => ($voucher = PaymentVoucher::find($sourceId)) ? ($voucher->client ?? $voucher->supplier) : null,
            default => null,
        };
    }

    /**
     * A missing *required* account mapping used to make a post*() method
     * quietly return null before ever calling post() — the caller (e.g.
     * InvoiceController::doSend()) never checks that return value, and the
     * status flip + posting call sit in the same DB::transaction(), so
     * nothing rolled back: the invoice was marked sent, stock deducted,
     * with zero journal entry ever created. Throwing here instead lets
     * post()'s own transaction (and the caller's, since this runs inside
     * it) actually roll back, matching how an unbalanced entry is already
     * handled. Optional/conditional lines (e.g. VAT_INPUT on an expense
     * with no VAT) are intentionally not required here — omitting those
     * safely trips post()'s own balance check instead.
     */
    private function requireAccounts(array $accounts, string $context): void
    {
        $missing = array_keys(array_filter($accounts, fn ($account) => $account === null));

        if ($missing) {
            throw new \RuntimeException(
                "Cannot post {$context}: missing required account mapping(s) [".implode(', ', $missing).']. '
                .'Configure them in Settings > Semantic Account Mappings.'
            );
        }
    }

    /**
     * A specific BankAccount posts to its own dedicated ledger line (see
     * BankAccount::glAccount()) rather than every bank/cash account
     * sharing one generic Default Bank/Default Cash account — lazily
     * creates that line on first use, so an account created before this
     * existed still gets one instead of erroring.
     */
    private function bankOrCashAccount(Company $company, BankAccount $bankAccount): ?Account
    {
        return $bankAccount->glAccount();
    }

    /**
     * A specific Client posts to its own dedicated Accounts Receivable
     * sub-account (see Client::glAccount()) instead of every customer
     * sharing one generic Accounts Receivable account — falls back to
     * the shared account when there's no client to attribute this to
     * (e.g. a walk-in/POS sale), exactly like bankOrCashAccount() falls
     * back to nothing rather than erroring.
     */
    private function receivableAccount(Company $company, ?Client $client, ?int $branchId = null): ?Account
    {
        return $client?->glAccount() ?? $this->account($company, 'ACCOUNTS_RECEIVABLE', $branchId);
    }

    /**
     * The supplier-side mirror of receivableAccount() above.
     */
    private function payableAccount(Company $company, ?Supplier $supplier, ?int $branchId = null): ?Account
    {
        return $supplier?->glAccount() ?? $this->account($company, 'ACCOUNTS_PAYABLE', $branchId);
    }

    /**
     * Carries a customer's/supplier's "Initial balance" into the General
     * Ledger. That field already fed the client statement and portal but
     * never the books, so AR/AP control accounts silently disagreed with
     * the per-party totals for any company onboarded mid-year.
     *
     * Positive = the customer owes us (debit their AR sub-account) or we
     * owe the supplier (credit their AP sub-account); the other side goes
     * to Owner's Equity (3000), same convention as OpeningBalanceController.
     * Idempotent per party: an unchanged balance/date is a no-op, a changed
     * one replaces the earlier posting (the deletion is audit-logged), and
     * zero removes it. Throws PeriodLockedException rather than touching a
     * closed period.
     */
    public function syncPartyOpeningBalance(Client|Supplier $party): ?JournalEntry
    {
        $company = $party->company ?? Company::findOrFail($party->company_id);
        $isClient = $party instanceof Client;
        $sourceType = $isClient ? 'client_opening_balance' : 'supplier_opening_balance';
        $amount = round((float) $party->initial_balance, 2);
        $date = ($party->initial_balance_date ?? $party->created_at ?? now())->copy()->startOfDay();

        $existing = JournalEntry::where('company_id', $company->id)
            ->where('source_type', $sourceType)->where('source_id', $party->id)->with('lines')->first();

        if ($existing && $company->accounting_lock_date && $existing->entry_date->startOfDay()->lte($company->accounting_lock_date)
            && (abs($amount) < 0.005 || ! $existing->entry_date->isSameDay($date) || abs((float) $existing->lines->sum('debit') - abs($amount)) > 0.005)) {
            throw new PeriodLockedException(__('The books are locked through :date — this opening balance was posted inside a closed period and cannot be changed.', ['date' => $company->accounting_lock_date->format('Y-m-d')]));
        }

        if (abs($amount) < 0.005) {
            if ($existing) {
                $this->deletePosting($company, $sourceType, $party->id);
            }

            return null;
        }

        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();
        if (! $equity) {
            throw new InvalidArgumentException(__('No Owner\'s Equity account (3000) found to balance the opening balance against.'));
        }

        $partyAccount = $party->glAccount();
        $abs = abs($amount);
        // "Debit side" of the party account: a receivable balance is a debit,
        // a payable balance a credit; a negative amount flips it.
        $partyIsDebit = $isClient ? $amount > 0 : $amount < 0;
        $lines = [
            ['account_id' => $partyAccount->id, 'debit' => $partyIsDebit ? $abs : 0, 'credit' => $partyIsDebit ? 0 : $abs, 'memo' => __('Opening balance')],
            ['account_id' => $equity->id, 'debit' => $partyIsDebit ? 0 : $abs, 'credit' => $partyIsDebit ? $abs : 0, 'memo' => __('Opening balance')],
        ];

        if ($existing && $existing->entry_date->isSameDay($date)) {
            $same = collect($lines)->every(fn ($l) => $existing->lines->contains(
                fn ($e) => $e->account_id === $l['account_id'] && abs((float) $e->debit - $l['debit']) < 0.005 && abs((float) $e->credit - $l['credit']) < 0.005
            ));
            if ($same) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($existing, $company, $sourceType, $party, $date, $lines) {
            if ($existing) {
                $this->deletePosting($company, $sourceType, $party->id);
            }

            return $this->post($company, $sourceType, $party->id, __('Opening balance — :name', ['name' => $party->name]), $date, $lines);
        });
    }

    // ---- Sales cycle ----------------------------------------------------

    public function postInvoiceIssued(Invoice $invoice): ?JournalEntry
    {
        $company = $invoice->company;
        // A branch can override where its own sales post (see
        // AccountMapping::branchOverridableKeys()), falling back to the
        // company-wide default for any key it hasn't — Hamly's own
        // per-location mapping screen works the same way.
        $branchId = $invoice->branch_id;
        $ar = $this->receivableAccount($company, $invoice->client, $branchId);
        $arRetention = $this->account($company, 'AR_RETENTION', $branchId);
        $revenue = $this->account($company, 'DEFAULT_SALES_REVENUE', $branchId);
        $vatOutput = $this->account($company, 'VAT_OUTPUT', $branchId);
        $discounts = $this->account($company, 'DEFAULT_SALES_DISCOUNTS', $branchId);

        $this->requireAccounts(['ACCOUNTS_RECEIVABLE' => $ar, 'DEFAULT_SALES_REVENUE' => $revenue, 'VAT_OUTPUT' => $vatOutput], 'invoice');

        // The Chart of Accounts is always kept in the company's base
        // currency, so a foreign-currency invoice is converted through its
        // exchange_rate before it ever reaches a journal line — every
        // amount below this point is a base-currency amount. total is
        // re-derived from the converted components (not rounded
        // independently from invoice->total) so the entry balances exactly
        // even after each component's own rounding.
        $rate = (float) $invoice->exchange_rate ?: 1.0;
        $subtotal = round((float) $invoice->subtotal * $rate, 2);
        $vatTotal = round((float) $invoice->vat_total * $rate, 2);
        $discountTotal = round((float) $invoice->discount_total * $rate, 2);
        $retentionAmountRaw = round((float) $invoice->retention_amount * $rate, 2);
        $total = round($subtotal - $discountTotal + $vatTotal, 2);

        // A retained portion of the receivable isn't collectible until the
        // retention is released later, so it's tracked in its own AR account
        // rather than blended into ordinary receivables.
        $retentionAmount = min($retentionAmountRaw, $total);
        $regularAr = round($total - $retentionAmount, 2);

        $lines = [];

        if ($regularAr > 0) {
            $lines[] = ['account_id' => $ar->id, 'debit' => $regularAr, 'memo' => $invoice->invoice_number];
        }

        if ($retentionAmount > 0) {
            $lines[] = ['account_id' => ($arRetention ?: $ar)->id, 'debit' => $retentionAmount, 'memo' => __('Retention held on :number', ['number' => $invoice->invoice_number])];
        }

        $lines[] = ['account_id' => $revenue->id, 'credit' => $subtotal];
        $lines[] = ['account_id' => $vatOutput->id, 'credit' => $vatTotal];

        if ($discountTotal > 0 && $discounts) {
            $lines[] = ['account_id' => $discounts->id, 'debit' => $discountTotal];
        }

        // Only relieve inventory when stock was actually deducted for this
        // invoice (InvoiceController::doSend() sets stock_deducted only
        // when a warehouse was selected and tracked-inventory lines exist)
        // — otherwise there is no physical stock movement to match a COGS
        // entry to. Cost is each item's standard cost (purchase_price),
        // the same figure the Inventory Valuation report already uses, not
        // whatever this particular invoice's line price was.
        if ($invoice->stock_deducted) {
            $invoice->loadMissing('items.item');
            $cogsAmount = \App\Services\Inventory\FifoCosting::enabled($company)
                ? app(\App\Services\Inventory\FifoCosting::class)->consume($invoice)
                : round((float) $invoice->items
                    ->filter(fn ($line) => $line->item?->track_inventory)
                    ->sum(fn ($line) => $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id) * (float) ($line->item->purchase_price ?? 0)), 2);

            if ($cogsAmount > 0) {
                $cogs = $this->account($company, 'COGS_DEFAULT');
                $inventoryAsset = $this->account($company, 'INVENTORY_ASSET');
                $this->requireAccounts(['COGS_DEFAULT' => $cogs, 'INVENTORY_ASSET' => $inventoryAsset], 'invoice (COGS)');

                $lines[] = ['account_id' => $cogs->id, 'debit' => $cogsAmount, 'memo' => __('Cost of goods sold for :number', ['number' => $invoice->invoice_number])];
                $lines[] = ['account_id' => $inventoryAsset->id, 'credit' => $cogsAmount];
            }
        }

        $entry = $this->post($company, 'invoice', $invoice->id, __('Invoice :number issued', ['number' => $invoice->invoice_number]), $invoice->issue_date, $lines);

        if ($entry) {
            $this->applyCostCenterLinks($entry, 'invoice', $invoice->id);
        }

        return $entry;
    }

    public function postCreditNote(CreditNote $creditNote): ?JournalEntry
    {
        $company = $creditNote->company;
        $branchId = $creditNote->branch_id;
        $ar = $this->receivableAccount($company, $creditNote->client, $branchId);
        $revenue = $this->account($company, 'DEFAULT_SALES_REVENUE', $branchId);
        $vatOutput = $this->account($company, 'VAT_OUTPUT', $branchId);

        $this->requireAccounts(['ACCOUNTS_RECEIVABLE' => $ar, 'DEFAULT_SALES_REVENUE' => $revenue, 'VAT_OUTPUT' => $vatOutput], 'credit note');

        // Same base-currency conversion as postInvoiceIssued() — a credit
        // note against a foreign-currency invoice previously posted its
        // raw foreign-currency subtotal/vat_total/total straight into the
        // base-currency ledger with no conversion at all.
        $rate = (float) $creditNote->exchange_rate ?: 1.0;
        $subtotal = round((float) $creditNote->subtotal * $rate, 2);
        $vatTotal = round((float) $creditNote->vat_total * $rate, 2);
        $total = round($subtotal + $vatTotal, 2);

        $lines = [
            ['account_id' => $revenue->id, 'debit' => $subtotal, 'memo' => $creditNote->credit_note_number],
            ['account_id' => $vatOutput->id, 'debit' => $vatTotal],
            ['account_id' => $ar->id, 'credit' => $total],
        ];

        // Goods taken back into stock: the cost that was expensed when they were
        // sold comes back (Dr Inventory, Cr COGS). Base-currency cost, so no rate.
        $stockCost = round((float) $creditNote->stock_return_cost, 2);
        if ($stockCost > 0) {
            $cogs = $this->account($company, 'COGS_DEFAULT');
            $inventoryAsset = $this->account($company, 'INVENTORY_ASSET');
            $this->requireAccounts(['COGS_DEFAULT' => $cogs, 'INVENTORY_ASSET' => $inventoryAsset], 'credit note (stock return)');

            $lines[] = ['account_id' => $inventoryAsset->id, 'debit' => $stockCost, 'memo' => __('Goods returned for :number', ['number' => $creditNote->credit_note_number])];
            $lines[] = ['account_id' => $cogs->id, 'credit' => $stockCost];
        }

        return $this->post($company, 'credit_note', $creditNote->id, __('Credit note :number', ['number' => $creditNote->credit_note_number]), $creditNote->issue_date, $lines);
    }

    /**
     * A debit note is the mirror image of a credit note: it raises what
     * the customer owes rather than reducing it, so the lines are exactly
     * postCreditNote()'s reversed (AR debited, revenue and VAT credited) —
     * the same shape as postInvoiceIssued() without the retention/COGS
     * handling a full invoice carries.
     */
    public function postDebitNote(DebitNote $debitNote): ?JournalEntry
    {
        $company = $debitNote->company;
        $branchId = $debitNote->branch_id;
        $ar = $this->receivableAccount($company, $debitNote->client, $branchId);
        $revenue = $this->account($company, 'DEFAULT_SALES_REVENUE', $branchId);
        $vatOutput = $this->account($company, 'VAT_OUTPUT', $branchId);

        $this->requireAccounts(['ACCOUNTS_RECEIVABLE' => $ar, 'DEFAULT_SALES_REVENUE' => $revenue, 'VAT_OUTPUT' => $vatOutput], 'debit note');

        // Same base-currency conversion as postCreditNote()/postInvoiceIssued().
        $rate = (float) $debitNote->exchange_rate ?: 1.0;
        $subtotal = round((float) $debitNote->subtotal * $rate, 2);
        $vatTotal = round((float) $debitNote->vat_total * $rate, 2);
        $total = round($subtotal + $vatTotal, 2);

        $lines = [
            ['account_id' => $ar->id, 'debit' => $total, 'memo' => $debitNote->debit_note_number],
            ['account_id' => $revenue->id, 'credit' => $subtotal],
            ['account_id' => $vatOutput->id, 'credit' => $vatTotal],
        ];

        return $this->post($company, 'debit_note', $debitNote->id, __('Debit note :number', ['number' => $debitNote->debit_note_number]), $debitNote->issue_date, $lines);
    }

    /**
     * An invoice with retention books the held-back part to AR — retention
     * (see postInvoiceIssued()). Money that comes in must relieve the same
     * two accounts, or retention would stay open forever while ordinary
     * receivables went negative. The customer pays the ordinary part first;
     * whatever is paid beyond it is the retention being released.
     *
     * @return array{0: float, 1: float} [ordinary receivable relieved, retention relieved] in base currency
     */
    private function splitInvoiceRelief(Invoice $invoice, InvoicePayment $payment): array
    {
        $rate = (float) $invoice->exchange_rate ?: 1.0;
        $paymentBase = round((float) $payment->amount * $rate, 2);
        $retentionBase = round((float) $invoice->retention_amount * $rate, 2);

        if ($retentionBase <= 0) {
            return [$paymentBase, 0.0];
        }

        $total = round(round((float) $invoice->subtotal * $rate, 2) - round((float) $invoice->discount_total * $rate, 2) + round((float) $invoice->vat_total * $rate, 2), 2);
        $retentionBase = min($retentionBase, $total);
        $ordinaryTotal = round($total - $retentionBase, 2);

        $paidBefore = round((float) InvoicePayment::withoutGlobalScopes()->where('invoice_id', $invoice->id)->where('id', '<', $payment->id)->sum('amount') * $rate, 2);

        $ordinaryRoom = max(0.0, round($ordinaryTotal - $paidBefore, 2));
        $ordinary = min($paymentBase, $ordinaryRoom);
        $retentionRoom = max(0.0, round($retentionBase - max(0.0, $paidBefore - $ordinaryTotal), 2));
        $retention = min(round($paymentBase - $ordinary, 2), $retentionRoom);

        // Anything beyond the invoice total is an overpayment and stays on ordinary receivables.
        return [round($paymentBase - $retention, 2), $retention];
    }

    /**
     * Commercial audit finding: FX_GAINS/FX_LOSSES were mappable accounts
     * with no code ever posting to them — every payment was converted at
     * the invoice's own booked exchange_rate, so a real rate movement
     * between issue and settlement was silently absorbed rather than
     * recognized. Accounts Receivable is relieved at the rate it was
     * booked at (what the invoice's own total represents in base
     * currency); cash/bank records what was actually received at the
     * payment's own rate. The difference is the realized gain or loss.
     * When the payment carries no rate of its own (same-currency
     * companies, the overwhelming majority here, or a payment recorded
     * before this field existed) it defaults to the invoice's rate and
     * the difference is exactly zero — no behavior change for those.
     */
    public function postInvoicePayment(InvoicePayment $payment): ?JournalEntry
    {
        $invoice = $payment->invoice;
        $company = $invoice->company;
        $ar = $this->receivableAccount($company, $invoice->client);
        $cashOrBank = $payment->bankAccount
            ? $this->bankOrCashAccount($company, $payment->bankAccount)
            : $this->account($company, $payment->method === 'cash' ? 'DEFAULT_CASH' : 'DEFAULT_BANK');

        $this->requireAccounts(['ACCOUNTS_RECEIVABLE' => $ar, 'DEFAULT_CASH/DEFAULT_BANK' => $cashOrBank], 'invoice payment');

        $bookedRate = (float) $invoice->exchange_rate ?: 1.0;
        $paymentRate = (float) ($payment->exchange_rate ?: $bookedRate);

        $arRelief = round((float) $payment->amount * $bookedRate, 2);
        $cashReceived = round((float) $payment->amount * $paymentRate, 2);

        [$ordinaryRelief, $retentionRelief] = $this->splitInvoiceRelief($invoice, $payment);

        // A bank / card charge kept by the processor: the customer settled the
        // full amount (AR is relieved in full) but only the net reached the
        // bank, the difference being a fee expense.
        $fee = min(round((float) $payment->fee_amount * $paymentRate, 2), $cashReceived);
        $feeExpense = $fee > 0 ? $this->account($company, 'CARD_PROCESSING_FEE_EXPENSE') : null;
        if ($fee > 0) {
            $this->requireAccounts(['CARD_PROCESSING_FEE_EXPENSE' => $feeExpense], 'invoice payment fee');
        }

        $lines = [
            ['account_id' => $cashOrBank->id, 'debit' => round($cashReceived - $fee, 2)],
            ['account_id' => $ar->id, 'credit' => round($arRelief - $retentionRelief, 2)],
        ];
        if ($fee > 0) {
            $lines[] = ['account_id' => $feeExpense->id, 'debit' => $fee, 'memo' => __('Bank / card fee')];
        }
        if ($retentionRelief > 0) {
            $arRetention = $this->account($company, 'AR_RETENTION', $invoice->branch_id) ?: $ar;
            $lines[] = ['account_id' => $arRetention->id, 'credit' => $retentionRelief, 'memo' => __('Retention released on :number', ['number' => $invoice->invoice_number])];
        }

        $this->appendFxDifference($company, $lines, $cashReceived - $arRelief, 'invoice payment');

        return $this->post($company, 'invoice_payment', $payment->id, __('Payment received for :number', ['number' => $invoice->invoice_number]), $payment->paid_at, $lines);
    }

    /**
     * Cash the claimant was already given up front, netted off against what the
     * company owes back on an approved expense claim: the claim's expenses were
     * booked as payable, the advance sits in Employee Advances, so one entry
     * moves the advance across and the payback shrinks by that amount.
     */
    public function postExpenseClaimAdvance(\App\Models\ExpenseClaim $claim): ?JournalEntry
    {
        $company = $claim->company;
        $payable = $this->account($company, 'ACCOUNTS_PAYABLE');
        $advances = $this->account($company, 'EMPLOYEE_ADVANCES');
        $this->requireAccounts(['ACCOUNTS_PAYABLE' => $payable, 'EMPLOYEE_ADVANCES' => $advances], 'expense claim advance');

        return $this->post($company, 'expense_claim_advance', $claim->id, __('Advance settled against expense claim :n', ['n' => $claim->claim_number]), now(), [
            ['account_id' => $payable->id, 'debit' => $claim->advance_amount],
            ['account_id' => $advances->id, 'credit' => $claim->advance_amount],
        ]);
    }

    public function postReceiptVoucher(ReceiptVoucher $voucher): ?JournalEntry
    {
        $company = $voucher->company;
        $bankAccount = $voucher->bankAccount;
        // A post-dated cheque isn't real cash yet — it sits in the
        // holding account until postReceiptVoucherChequeClearance() moves
        // it into the bank account it actually clears into.
        $cashOrBank = $voucher->isUnclearedCheque()
            ? $this->account($company, 'CHEQUES_RECEIVED_HOLDING')
            : ($bankAccount ? $this->bankOrCashAccount($company, $bankAccount) : null);

        // An explicit counter account on the voucher always wins (e.g. the
        // user knows this receipt should be credited to a specific account).
        // Otherwise: linked to one invoice, OR split across several via
        // ReceiptVoucherAllocation (see its own doc block — one real
        // transfer settling more than one invoice), settles Accounts
        // Receivable either way; cash an employee hands back with nothing
        // else attached is unused advance being returned — it relieves Due
        // from Employees, not Other Income (the money was never ours to
        // earn, it was simply handed back); anything else is a general
        // receipt booked to Other Income.
        $settlesInvoices = $voucher->invoice_id || $voucher->allocations()->exists();

        $counterpart = $voucher->counterAccount
            ?? ($voucher->is_supplier_refund && $voucher->supplier ? $voucher->supplier->glAccount() : null)
            ?? (($voucher->settles_opening_balance || $voucher->is_customer_deposit) && $voucher->client
                ? $voucher->client->glAccount()
                : null)
            ?? ($settlesInvoices
                ? $this->receivableAccount($company, $voucher->client ?? $voucher->invoice?->client)
                : ($voucher->party_type === 'employee'
                    ? $this->account($company, 'EMPLOYEE_ADVANCES')
                    : $this->account($company, 'OTHER_INCOME_DEFAULT')));

        $this->requireAccounts(['DEFAULT_CASH/DEFAULT_BANK' => $cashOrBank, 'counterpart' => $counterpart], 'receipt voucher');

        // Part of what the customer paid may be retention being released:
        // that part relieves AR — retention, not ordinary receivables.
        $retentionRelief = 0.0;
        $retentionAccount = null;
        if ($settlesInvoices && ! $voucher->counterAccount) {
            $pairs = [];
            if ($voucher->invoice_id && $voucher->invoice_payment_id) {
                $pairs[] = [$voucher->invoice, InvoicePayment::withoutGlobalScopes()->find($voucher->invoice_payment_id)];
            }
            foreach ($voucher->allocations()->whereNotNull('invoice_payment_id')->with('invoice', 'invoicePayment')->get() as $allocation) {
                $pairs[] = [$allocation->invoice, $allocation->invoicePayment];
            }
            foreach ($pairs as [$invoice, $payment]) {
                if ($invoice && $payment && (float) $invoice->retention_amount > 0) {
                    $retentionRelief += $this->splitInvoiceRelief($invoice, $payment)[1];
                    $retentionAccount ??= $this->account($company, 'AR_RETENTION', $invoice->branch_id);
                }
            }
            $retentionRelief = min(round($retentionRelief, 2), round((float) $voucher->amount, 2));
        }

        // A bank / card charge kept out of the deposit: the party settled the full
        // amount, only the net reached the bank, the rest is a fee expense.
        $fee = $voucher->isUnclearedCheque() ? 0.0 : min(round((float) $voucher->fee_amount, 2), round((float) $voucher->amount, 2));
        $feeExpense = $fee > 0 ? $this->account($company, 'CARD_PROCESSING_FEE_EXPENSE') : null;
        if ($fee > 0) {
            $this->requireAccounts(['CARD_PROCESSING_FEE_EXPENSE' => $feeExpense], 'receipt voucher fee');
        }

        $lines = [['account_id' => $cashOrBank->id, 'debit' => round((float) $voucher->amount - $fee, 2)]];
        if ($fee > 0) {
            $lines[] = ['account_id' => $feeExpense->id, 'debit' => $fee, 'memo' => __('Bank / card fee')];
        }
        if ($retentionRelief > 0) {
            $lines[] = ['account_id' => $counterpart->id, 'credit' => round((float) $voucher->amount - $retentionRelief, 2)];
            $lines[] = ['account_id' => ($retentionAccount ?: $counterpart)->id, 'credit' => $retentionRelief, 'memo' => __('Retention released')];
        } else {
            $lines[] = ['account_id' => $counterpart->id, 'credit' => $voucher->amount];
        }

        return $this->post($company, 'receipt_voucher', $voucher->id, __('Receipt voucher :number', ['number' => $voucher->voucher_number]), $voucher->date, $lines);
    }

    /**
     * The cheque actually clearing the bank — a pure reclass from the
     * holding account into the bank account it was deposited into.
     * Accounts Receivable was already relieved when the cheque was
     * accepted (postReceiptVoucher()), so this never touches it again.
     */
    public function postReceiptVoucherChequeClearance(ReceiptVoucher $voucher): ?JournalEntry
    {
        $company = $voucher->company;
        $holding = $this->account($company, 'CHEQUES_RECEIVED_HOLDING');
        $bank = $this->bankOrCashAccount($company, $voucher->bankAccount);

        $this->requireAccounts(['CHEQUES_RECEIVED_HOLDING' => $holding, 'bank account' => $bank], 'receipt voucher cheque clearance');

        return $this->post($company, 'receipt_voucher_cheque_clearance', $voucher->id, __('Cheque :number cleared — :voucher', ['number' => $voucher->cheque_number, 'voucher' => $voucher->voucher_number]), $voucher->cheque_cleared_at, [
            ['account_id' => $bank->id, 'debit' => $voucher->amount],
            ['account_id' => $holding->id, 'credit' => $voucher->amount],
        ]);
    }

    // ---- Purchase cycle ---------------------------------------------------

    public function postBillPosted(Bill $bill): ?JournalEntry
    {
        $company = $bill->company;
        $branchId = $bill->branch_id;
        $ap = $this->payableAccount($company, $bill->supplier, $branchId);
        $expenseAccount = $this->account($company, 'DEFAULT_OPERATING_EXPENSES', $branchId);
        $vatInput = $this->account($company, 'VAT_INPUT', $branchId);

        $this->requireAccounts(['ACCOUNTS_PAYABLE' => $ap, 'DEFAULT_OPERATING_EXPENSES' => $expenseAccount, 'VAT_INPUT' => $vatInput], 'bill');

        // Converted to the company's base currency the same way as
        // postInvoiceIssued() — see the note there on why total is
        // re-derived from the converted components rather than converted
        // independently (keeps the entry balanced after rounding).
        $rate = (float) $bill->exchange_rate ?: 1.0;
        $subtotal = round((float) $bill->subtotal * $rate, 2);
        $discountTotal = round((float) $bill->discount_total * $rate, 2);
        $vatTotal = round((float) $bill->vat_total * $rate, 2);
        $net = round($subtotal - $discountTotal, 2);
        $total = round($net + $vatTotal, 2);

        // A line for a tracked-inventory item is a purchase of stock, not
        // an expense — it belongs on the balance sheet as Inventory Asset
        // until the item is sold (see postInvoiceIssued(), which relieves
        // it to COGS at that point), regardless of any per-line override.
        // Short of that, an explicit per-line "GL Account" override wins
        // (e.g. Fixed Assets for a capital purchase bought on a bill).
        // Every other line — including a bill with no line items
        // persisted at all, which some lower-level callers still post
        // directly — falls into the implicit Default Operating Expenses
        // bucket, same as before either of these overrides existed.
        //
        // Each explicit bucket's share of the discount/VAT-exclusive
        // header subtotal is computed the same way the old two-bucket
        // (capitalized/expensed) split always was: as a share of
        // $bill->subtotal itself, not of however much its own matching
        // line items add up to — so a header-only bill (no items at all)
        // still posts its whole net amount to the default bucket exactly
        // as it always has. The default bucket then absorbs whatever's
        // left after every explicit bucket is rounded, so the buckets
        // always sum to $net exactly.
        $bill->loadMissing('items.item');
        $lineSubtotal = (float) $bill->subtotal;
        $inventoryAsset = null;
        $explicitBucketSubtotals = [];

        // Standard costing with variances switched on: stock goes into
        // Inventory at the item's standard cost and what was paid above or
        // below that goes to Purchase Price Variance, so the Inventory
        // account keeps agreeing with the stock valuation. $standardValue
        // sums each tracked line's standard cost; a line whose item has no
        // standard cost is taken at what was paid for it (no variance).
        $recordVariance = $company->inventory_ppv_enabled
            && ($company->inventory_costing_method ?? 'standard') === 'standard'
            && $lineSubtotal > 0.004;
        $varianceAccount = $recordVariance ? $this->account($company, 'PURCHASE_PRICE_VARIANCE', $branchId) : null;
        $standardValue = 0.0;

        foreach ($bill->items as $line) {
            $lineAmount = (float) $line->quantity * (float) $line->unit_price;

            if ($line->item?->track_inventory) {
                if (! $inventoryAsset) {
                    $inventoryAsset = $this->account($company, 'INVENTORY_ASSET');
                    $this->requireAccounts(['INVENTORY_ASSET' => $inventoryAsset], 'bill (inventory capitalization)');
                }
                $explicitBucketSubtotals[$inventoryAsset->id] = ($explicitBucketSubtotals[$inventoryAsset->id] ?? 0) + $lineAmount;

                if ($varianceAccount) {
                    $standardCost = (float) ($line->item->purchase_price ?? 0);
                    $standardValue += $standardCost > 0
                        ? $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id) * $standardCost
                        : $net * $lineAmount / $lineSubtotal;
                }
            } elseif ($line->account_id) {
                $explicitBucketSubtotals[$line->account_id] = ($explicitBucketSubtotals[$line->account_id] ?? 0) + $lineAmount;
            }
        }

        $lines = [];
        $allocated = 0.0;

        foreach ($explicitBucketSubtotals as $accountId => $bucketSubtotal) {
            $share = $lineSubtotal > 0.005 ? min($bucketSubtotal / $lineSubtotal, 1.0) : 0.0;
            $amount = round($net * $share, 2);
            $allocated += $amount;

            if ($varianceAccount && $inventoryAsset && $accountId === $inventoryAsset->id && $amount > 0.004) {
                $atStandard = round($standardValue, 2);
                $variance = round($amount - $atStandard, 2);
                if ($atStandard > 0.004) {
                    $lines[] = ['account_id' => $accountId, 'debit' => $atStandard];
                }

                if (abs($variance) > 0.004) {
                    $lines[] = $variance > 0
                        ? ['account_id' => $varianceAccount->id, 'debit' => $variance, 'memo' => __('Purchase price variance')]
                        : ['account_id' => $varianceAccount->id, 'credit' => abs($variance), 'memo' => __('Purchase price variance')];
                }

                continue;
            }

            if ($amount > 0.004) {
                $lines[] = ['account_id' => $accountId, 'debit' => $amount];
            }
        }

        $defaultBucketAmount = round($net - $allocated, 2);
        if ($defaultBucketAmount > 0.004) {
            $lines[] = ['account_id' => $expenseAccount->id, 'debit' => $defaultBucketAmount];
        }

        $lines[] = ['account_id' => $vatInput->id, 'debit' => $vatTotal];
        $lines[] = ['account_id' => $ap->id, 'credit' => $total];

        // Reverse charge: the supplier charged no Saudi VAT, so the buyer
        // self-assesses it — output tax and input tax of the same amount
        // in the same entry (nets to zero when fully recoverable). Being
        // part of the bill's own entry, voiding the bill reverses it too.
        $reverseChargeVat = 0.0;
        if ($bill->reverse_charge) {
            $vatOutput = $this->account($company, 'VAT_OUTPUT', $branchId);
            $this->requireAccounts(['VAT_OUTPUT' => $vatOutput], 'bill (reverse charge)');
            $reverseChargeVat = round($net * 0.15, 2);

            if ($reverseChargeVat > 0.004) {
                $lines[] = ['account_id' => $vatInput->id, 'debit' => $reverseChargeVat, 'memo' => __('Reverse charge input VAT')];
                $lines[] = ['account_id' => $vatOutput->id, 'credit' => $reverseChargeVat, 'memo' => __('Reverse charge output VAT')];
            }
        }

        if ($bill->reverse_charge && abs((float) $bill->reverse_charge_vat - $reverseChargeVat) > 0.004) {
            $bill->forceFill(['reverse_charge_vat' => $reverseChargeVat])->saveQuietly();
        }

        $entry = $this->post($company, 'bill', $bill->id, __('Bill :number posted', ['number' => $bill->bill_number]), $bill->bill_date, $lines);

        if ($entry) {
            $this->applyCostCenterLinks($entry, 'bill', $bill->id);
        }

        return $entry;
    }

    /**
     * "most expenses today, since nothing yet threads a cost centre onto
     * a bill or expense posting" (FinancialReportService::
     * profitLossByCostCentre()'s own docblock) — CostCenterController
     * already lets a company tag an Invoice or Bill with one or more cost
     * centres (CostCenterLink, split by allocation_percent), and can even
     * require it before sending/posting (cost_center_required_on_sales/
     * _expenses), but nothing ever carried that tag onto the
     * JournalEntryLine rows every OTHER cost-centre report
     * (trialBalanceGrouped(), generalLedger(), journalExport()) actually
     * reads — only profitLossByCostCentre() had its own special-cased,
     * invoice-only fallback to CostCenterLink, which this leaves
     * untouched (it still matters for data posted before this existed).
     *
     * Only revenue/expense-type lines are tagged — AR/AP/VAT/inventory
     * lines are balance-sheet control accounts, not part of any
     * segment's own P&L. A single link (the overwhelmingly common case)
     * just stamps cost_center_id directly; two or more only split a
     * taggable line across them when their allocation_percent values
     * actually sum to 100% — anything else is left exactly as it was
     * (unassigned) rather than risk silently wrong proportions. The last
     * link in a split absorbs whatever rounding remainder is left, so
     * the split always sums to exactly the original line's amount.
     *
     * Also called directly (not just from the two posting paths above)
     * by CostCenterController::retagPeriod() after it replaces a
     * document's CostCenterLink rows — an ALREADY-posted invoice/bill's
     * journal lines otherwise kept their stale (or entirely absent)
     * cost_center_id forever, since retagging only ever touched
     * CostCenterLink itself.
     */
    public function applyCostCenterLinks(JournalEntry $entry, string $entityType, int $entityId): void
    {
        $links = CostCenterLink::where('company_id', $entry->company_id)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->get();

        if ($links->isEmpty()) {
            return;
        }

        $taggableLines = $entry->lines()->with('account')->get()
            ->filter(fn (JournalEntryLine $line) => in_array($line->account->type, ['revenue', 'expense'], true));

        if ($taggableLines->isEmpty()) {
            return;
        }

        if ($links->count() === 1) {
            $taggableLines->each(fn (JournalEntryLine $line) => $line->update(['cost_center_id' => $links->first()->cost_center_id]));

            return;
        }

        if (abs(round((float) $links->sum('allocation_percent'), 2) - 100.0) > 0.05) {
            return;
        }

        foreach ($taggableLines as $line) {
            $isDebit = (float) $line->debit > 0;
            $amount = $isDebit ? (float) $line->debit : (float) $line->credit;
            $remaining = $amount;

            foreach ($links->values() as $index => $link) {
                $share = $index === $links->count() - 1 ? $remaining : round($amount * ((float) $link->allocation_percent / 100), 2);
                $remaining = round($remaining - $share, 2);

                if ($share <= 0.004) {
                    continue;
                }

                JournalEntryLine::create([
                    'journal_entry_id' => $entry->id,
                    'account_id' => $line->account_id,
                    'debit' => $isDebit ? $share : 0,
                    'credit' => $isDebit ? 0 : $share,
                    'memo' => $line->memo,
                    'cost_center_id' => $link->cost_center_id,
                ]);
            }

            $line->delete();
        }
    }

    /**
     * Mirrors postInvoicePayment()'s FX treatment for the purchase side:
     * Accounts Payable is relieved at the bill's own booked rate, cash/
     * bank records what was actually paid at the payment's own rate, and
     * the difference posts as a realized gain or loss.
     */
    public function postBillPayment(BillPayment $payment): ?JournalEntry
    {
        $bill = $payment->bill;
        $company = $bill->company;
        $ap = $this->payableAccount($company, $bill->supplier);
        $cashOrBank = $payment->bankAccount
            ? $this->bankOrCashAccount($company, $payment->bankAccount)
            : $this->account($company, $payment->method === 'cash' ? 'DEFAULT_CASH' : 'DEFAULT_BANK');

        $this->requireAccounts(['ACCOUNTS_PAYABLE' => $ap, 'DEFAULT_CASH/DEFAULT_BANK' => $cashOrBank], 'bill payment');

        $bookedRate = (float) $bill->exchange_rate ?: 1.0;
        $paymentRate = (float) ($payment->exchange_rate ?: $bookedRate);

        $apRelief = round((float) $payment->amount * $bookedRate, 2);
        $cashPaid = round((float) $payment->amount * $paymentRate, 2);

        $lines = [
            ['account_id' => $ap->id, 'debit' => $apRelief],
            ['account_id' => $cashOrBank->id, 'credit' => $cashPaid],
        ];

        $this->appendFxDifference($company, $lines, $apRelief - $cashPaid, 'bill payment');

        return $this->post($company, 'bill_payment', $payment->id, __('Payment made for :number', ['number' => $bill->bill_number]), $payment->paid_at, $lines);
    }

    /**
     * Appends an FX_GAINS credit or FX_LOSSES debit line for the given
     * base-currency difference — positive means a gain (more value than
     * expected), negative a loss. A zero difference (same currency, or no
     * payment-specific rate given) appends nothing, and post() already
     * drops zero-amount lines regardless.
     */
    private function appendFxDifference(Company $company, array &$lines, float $difference, string $context): void
    {
        $difference = round($difference, 2);

        if (abs($difference) <= self::TOLERANCE) {
            return;
        }

        $key = $difference > 0 ? 'FX_GAINS' : 'FX_LOSSES';
        $account = $this->account($company, $key);
        $this->requireAccounts([$key => $account], $context.' (FX)');

        $lines[] = $difference > 0
            ? ['account_id' => $account->id, 'credit' => abs($difference)]
            : ['account_id' => $account->id, 'debit' => abs($difference)];
    }

    /**
     * Period-end revaluation of open foreign-currency AR/AP balances against
     * a current market rate (see FxRevaluationController) — the unrealized
     * counterpart to appendFxDifference()'s realized gain/loss on
     * settlement. Nothing has actually been paid: this is a pure adjusting
     * entry that moves AR/AP to what today's rate says the outstanding
     * balance is really worth in base currency, landing the swing in the
     * same FX_GAINS/FX_LOSSES accounts. $arDelta/$apDelta are the total
     * base-currency change across every revalued document (revalued minus
     * booked) — always computed from each document's own original
     * exchange_rate, never a previous revaluation's rate, since the caller
     * reverses the prior run before posting a new one.
     */
    public function postFxRevaluation(Company $company, int $revaluationId, string $description, \DateTimeInterface $date, float $arDelta, float $apDelta): ?JournalEntry
    {
        $lines = [];

        if (abs(round($arDelta, 2)) > self::TOLERANCE) {
            $ar = $this->account($company, 'ACCOUNTS_RECEIVABLE');
            $this->requireAccounts(['ACCOUNTS_RECEIVABLE' => $ar], 'FX revaluation');
            $lines[] = $arDelta > 0
                ? ['account_id' => $ar->id, 'debit' => abs($arDelta)]
                : ['account_id' => $ar->id, 'credit' => abs($arDelta)];
        }

        if (abs(round($apDelta, 2)) > self::TOLERANCE) {
            $ap = $this->account($company, 'ACCOUNTS_PAYABLE');
            $this->requireAccounts(['ACCOUNTS_PAYABLE' => $ap], 'FX revaluation');
            $lines[] = $apDelta > 0
                ? ['account_id' => $ap->id, 'credit' => abs($apDelta)]
                : ['account_id' => $ap->id, 'debit' => abs($apDelta)];
        }

        $this->appendFxDifference($company, $lines, $arDelta - $apDelta, 'FX revaluation');

        return $this->post($company, 'fx_revaluation', $revaluationId, $description, $date, $lines);
    }

    private function usesPurchasePriceVariance(Company $company): bool
    {
        return (bool) $company->inventory_ppv_enabled
            && ($company->inventory_costing_method ?? 'standard') === 'standard';
    }

    /**
     * What the stock lines of a purchase return were worth in Inventory when
     * the bill brought them in, in base currency — the same figure
     * postBillPosted() debited for those units (the line's share of the
     * discounted bill, or standard cost when variances are recorded). Also
     * returns what the same lines add up to on the return itself, so the
     * difference can be booked as a price variance.
     *
     * @return array{0: float, 1: float} [stock cost, tracked lines at return price]
     */
    private function returnedStockCost(PurchaseReturn $purchaseReturn, float $returnRate): array
    {
        $bill = $purchaseReturn->bill;
        if (! $bill) {
            return [0.0, 0.0];
        }

        $company = $purchaseReturn->company;
        $purchaseReturn->loadMissing('items.billItem.item');

        $billRate = (float) $bill->exchange_rate ?: 1.0;
        $billSubtotal = (float) $bill->subtotal;
        $net = round(round($billSubtotal * $billRate, 2) - round((float) $bill->discount_total * $billRate, 2), 2);
        $atStandard = $this->usesPurchasePriceVariance($company);

        $cost = 0.0;
        $tracked = 0.0;

        foreach ($purchaseReturn->items as $line) {
            $billLine = $line->billItem;
            $item = $billLine?->item;

            if (! $billLine || ! $item || ! $item->track_inventory) {
                continue;
            }

            $billQty = (float) $billLine->quantity;
            if ($billQty <= 0) {
                continue;
            }

            $returnQty = min((float) $line->quantity, $billQty);
            $standardCost = (float) ($item->purchase_price ?? 0);

            if ($atStandard && $standardCost > 0) {
                $cost += $item->baseQuantityFor($returnQty, $billLine->unit_id) * $standardCost;
            } elseif ($billSubtotal > 0.004) {
                $cost += $net * (($billQty * (float) $billLine->unit_price) / $billSubtotal) * ($returnQty / $billQty);
            }

            $tracked += (float) $line->quantity * (float) $line->unit_price * $returnRate;
        }

        return [round($cost, 2), round($tracked, 2)];
    }

    /**
     * Mirrors postCreditNote() for the purchase side: reduces what we owe
     * the supplier and reverses the previously recorded expense + input
     * VAT. Purely internal bookkeeping — not a ZATCA-regulated document,
     * since ZATCA only regulates what a business issues as the seller.
     */
    public function postPurchaseReturn(PurchaseReturn $purchaseReturn): ?JournalEntry
    {
        $company = $purchaseReturn->company;
        $branchId = $purchaseReturn->branch_id;
        $ap = $this->payableAccount($company, $purchaseReturn->supplier, $branchId);
        $expenseAccount = $this->account($company, 'DEFAULT_OPERATING_EXPENSES', $branchId);
        $vatInput = $this->account($company, 'VAT_INPUT', $branchId);

        $this->requireAccounts(['ACCOUNTS_PAYABLE' => $ap, 'DEFAULT_OPERATING_EXPENSES' => $expenseAccount, 'VAT_INPUT' => $vatInput], 'purchase return');

        // Same base-currency conversion as postCreditNote() — a return
        // against a foreign-currency bill previously posted its raw
        // foreign-currency amounts straight into the base-currency ledger.
        $rate = (float) $purchaseReturn->exchange_rate ?: 1.0;
        $subtotal = round((float) $purchaseReturn->subtotal * $rate, 2);
        $vatTotal = round((float) $purchaseReturn->vat_total * $rate, 2);
        $total = round($subtotal + $vatTotal, 2);

        // Goods that go back to the supplier leave Inventory at the cost they
        // came in at — crediting the whole return to expenses (as this used to)
        // left Inventory overstated and expenses understated for good.
        [$stockCost, $trackedAmount] = $this->returnedStockCost($purchaseReturn, $rate);

        $lines = [
            ['account_id' => $ap->id, 'debit' => $total, 'memo' => $purchaseReturn->return_number],
        ];

        $ppvPart = 0.0;
        if ($stockCost > 0.004) {
            $inventoryAsset = $this->account($company, 'INVENTORY_ASSET');
            $this->requireAccounts(['INVENTORY_ASSET' => $inventoryAsset], 'purchase return (inventory)');
            $lines[] = ['account_id' => $inventoryAsset->id, 'credit' => $stockCost, 'memo' => __('Goods returned to supplier')];

            // Standard costing with variances on: what the return is worth
            // above or below standard cost mirrors the variance the bill booked.
            $varianceAccount = $this->usesPurchasePriceVariance($company)
                ? $this->account($company, 'PURCHASE_PRICE_VARIANCE', $branchId)
                : null;
            if ($varianceAccount) {
                $ppvPart = round($trackedAmount - $stockCost, 2);
                if (abs($ppvPart) > 0.004) {
                    $lines[] = $ppvPart > 0
                        ? ['account_id' => $varianceAccount->id, 'credit' => $ppvPart, 'memo' => __('Purchase price variance')]
                        : ['account_id' => $varianceAccount->id, 'debit' => abs($ppvPart), 'memo' => __('Purchase price variance')];
                } else {
                    $ppvPart = 0.0;
                }
            }
        }

        $expenseAmount = round($subtotal - $stockCost - $ppvPart, 2);
        if ($expenseAmount > 0.004) {
            $lines[] = ['account_id' => $expenseAccount->id, 'credit' => $expenseAmount];
        } elseif ($expenseAmount < -0.004) {
            $lines[] = ['account_id' => $expenseAccount->id, 'debit' => abs($expenseAmount)];
        }

        $lines[] = ['account_id' => $vatInput->id, 'credit' => $vatTotal];

        return $this->post($company, 'purchase_return', $purchaseReturn->id, __('Purchase return :number', ['number' => $purchaseReturn->return_number]), $purchaseReturn->issue_date, $lines);
    }

    /**
     * Credits a subcontractor's own bill for materials the company
     * bought from a third party and supplied to him — not a Purchase
     * Return, and never itself VAT-bearing (the VAT belongs to the
     * real third-party supplier's own bill, already captured there).
     * Same Dr AP / Cr Expense shape as postPurchaseReturn(), one line
     * instead of three since there's no subtotal/VAT split to make.
     */
    public function postSubcontractorDeduction(SubcontractorDeduction $deduction): ?JournalEntry
    {
        $company = $deduction->company;
        $branchId = $deduction->branch_id;
        $ap = $this->payableAccount($company, $deduction->supplier, $branchId);
        $expenseAccount = $this->account($company, 'DEFAULT_OPERATING_EXPENSES', $branchId);

        $this->requireAccounts(['ACCOUNTS_PAYABLE' => $ap, 'DEFAULT_OPERATING_EXPENSES' => $expenseAccount], 'subcontractor deduction');

        $rate = (float) $deduction->exchange_rate ?: 1.0;
        $amount = round((float) $deduction->amount * $rate, 2);

        $lines = [
            ['account_id' => $ap->id, 'debit' => $amount, 'memo' => $deduction->deduction_number],
            ['account_id' => $expenseAccount->id, 'credit' => $amount],
        ];

        return $this->post($company, 'subcontractor_deduction', $deduction->id, __('Subcontractor deduction :number', ['number' => $deduction->deduction_number]), $deduction->issue_date, $lines);
    }

    public function postPaymentVoucher(PaymentVoucher $voucher): ?JournalEntry
    {
        $company = $voucher->company;
        $bankAccount = $voucher->bankAccount;
        // A post-dated cheque we've written doesn't actually leave the
        // bank yet — it sits in the holding account until
        // postPaymentVoucherChequeClearance() moves it out of that bank
        // account once it clears.
        $cashOrBank = $voucher->isUnclearedCheque()
            ? $this->account($company, 'CHEQUES_ISSUED_HOLDING')
            : ($bankAccount ? $this->bankOrCashAccount($company, $bankAccount) : null);

        $counterpart = $this->paymentVoucherCounterpart($company, $voucher);

        $this->requireAccounts(['DEFAULT_CASH/DEFAULT_BANK' => $cashOrBank, 'counterpart' => $counterpart], 'payment voucher');

        $whtAmount = (float) $voucher->wht_amount;
        $extraLines = $voucher->lines;
        $extraLinesTotal = round((float) $extraLines->sum('amount'), 2);

        // Accounts Payable is relieved for the cash paid out AND the tax
        // withheld on the supplier's behalf — both are real settlements of
        // the payable, one to the supplier and one (eventually) to ZATCA.
        // Extra lines (e.g. the bank's own service charge and VAT on it,
        // deducted in the same transfer) each debit their own account and
        // add to what the bank/cash side is credited for — the actual
        // total that left the account in this one transaction — without
        // touching the main counterpart line at all.
        $lines = [
            ['account_id' => $counterpart->id, 'debit' => $voucher->amount + $whtAmount],
            ['account_id' => $cashOrBank->id, 'credit' => $voucher->amount + $extraLinesTotal],
        ];

        foreach ($extraLines as $extraLine) {
            $lines[] = ['account_id' => $extraLine->account_id, 'debit' => (float) $extraLine->amount, 'memo' => $extraLine->description];
        }

        if ($whtAmount > 0) {
            $whtPayable = $this->account($company, 'WHT_PAYABLE');
            $this->requireAccounts(['WHT_PAYABLE' => $whtPayable], 'payment voucher');
            $lines[] = ['account_id' => $whtPayable->id, 'credit' => $whtAmount];
        }

        return $this->post($company, 'payment_voucher', $voucher->id, __('Payment voucher :number', ['number' => $voucher->voucher_number]), $voucher->date, $lines);
    }

    /**
     * An explicit counter account on the voucher always wins. Otherwise:
     * linked to a bill settles that specific supplier's own Accounts
     * Payable sub-account (the bill already posted its accrual there —
     * see postBillPosted()); linked to an expense settles the shared
     * Accounts Payable instead (Expense has no formal supplier record to
     * resolve a sub-account from — just a free-text vendor_name — see
     * postExpense()); cash handed to an employee with nothing else
     * attached is a cash advance — an asset the employee still owes back,
     * not yet a real company cost — so it debits Due from Employees
     * rather than being recognized as an expense the moment it's handed
     * over (it becomes a real expense only when Expense::employee_id
     * later settles it, see postExpense()); anything else is a direct,
     * unaccrued payment booked straight to operating expenses.
     *
     * Also used by postBillPaymentLinkCorrection() to work out where a
     * voucher's cash actually landed when it was posted — always true to
     * re-derive this way as long as bill_id is still null at that point
     * (guaranteed by BillController::linkPayment()'s own query), since
     * nothing else this depends on (counterAccount, expense_id,
     * party_type) can change after posting.
     */
    private function paymentVoucherCounterpart(Company $company, PaymentVoucher $voucher): ?Account
    {
        return $voucher->counterAccount
            ?? ($voucher->is_customer_refund && $voucher->client ? $voucher->client->glAccount() : null)
            ?? (($voucher->settles_opening_balance || $voucher->is_supplier_advance) && $voucher->supplier
                ? $voucher->supplier->glAccount()
                : null)
            ?? ($voucher->bill_id
                ? $this->payableAccount($company, $voucher->bill->supplier)
                : ($voucher->expense_id
                    ? $this->account($company, 'ACCOUNTS_PAYABLE')
                    : ($voucher->party_type === 'employee'
                        ? $this->account($company, 'EMPLOYEE_ADVANCES')
                        : $this->account($company, 'DEFAULT_OPERATING_EXPENSES'))));
    }

    /**
     * "first record the payment voucher ... then i have created the
     * bills ... and link the payment voucher that's already created for
     * that supplier" — a voucher posted before its bill existed has no
     * bill to resolve its counterpart from yet, so its cash landed
     * wherever paymentVoucherCounterpart()'s fallback chain pointed at
     * the time — commonly Operating Expenses, or whatever counter
     * account was picked by hand. BillController::linkPayment() only
     * updates the bill's own paid/balance tracking; without this, the
     * bill's own Accounts Payable accrual is never actually relieved on
     * the ledger, and the voucher's original account keeps a balance
     * that was really settled days or months later. This posts the
     * missing reclassification: out of wherever the voucher's cash
     * landed, into the bill's own payable account, for exactly the
     * amount actually linked — a voucher can be split across several
     * bills, so this may be less than the voucher's own full amount.
     *
     * Returns null, posting nothing, when the voucher's own counterpart
     * already IS the bill's payable account (e.g. it was picked by hand
     * to match) — there is nothing to reclassify in that case.
     */
    public function postBillPaymentLinkCorrection(Bill $bill, PaymentVoucher $voucher, BillPayment $payment, float $amount): ?JournalEntry
    {
        $company = $bill->company;
        $billPayable = $this->payableAccount($company, $bill->supplier);
        $voucherCounterpart = $this->paymentVoucherCounterpart($company, $voucher);

        $this->requireAccounts(['ACCOUNTS_PAYABLE' => $billPayable, 'counterpart' => $voucherCounterpart], 'bill payment link');

        if ($billPayable->id === $voucherCounterpart->id) {
            return null;
        }

        $lines = [
            ['account_id' => $billPayable->id, 'debit' => $amount],
            ['account_id' => $voucherCounterpart->id, 'credit' => $amount],
        ];

        return $this->post($company, 'bill_payment', $payment->id, __('Reclassified :voucher against bill :bill', ['voucher' => $voucher->voucher_number, 'bill' => $bill->bill_number]), $payment->paid_at, $lines);
    }

    /**
     * The cheque we wrote actually clearing the bank — a pure reclass out
     * of the holding account and out of the bank account it clears
     * against. Accounts Payable was already relieved when the cheque was
     * issued (postPaymentVoucher()), so this never touches it again.
     */
    public function postPaymentVoucherChequeClearance(PaymentVoucher $voucher): ?JournalEntry
    {
        $company = $voucher->company;
        $holding = $this->account($company, 'CHEQUES_ISSUED_HOLDING');
        $bank = $this->bankOrCashAccount($company, $voucher->bankAccount);

        $this->requireAccounts(['CHEQUES_ISSUED_HOLDING' => $holding, 'bank account' => $bank], 'payment voucher cheque clearance');

        return $this->post($company, 'payment_voucher_cheque_clearance', $voucher->id, __('Cheque :number cleared — :voucher', ['number' => $voucher->cheque_number, 'voucher' => $voucher->voucher_number]), $voucher->cheque_cleared_at, [
            ['account_id' => $holding->id, 'debit' => $voucher->amount],
            ['account_id' => $bank->id, 'credit' => $voucher->amount],
        ]);
    }

    /**
     * Aggregates every payslip in the run into one entry rather than one
     * per employee — matches how a real payroll bank transfer works (a
     * single batch payment), and keeps the ledger from growing an entry
     * per headcount every pay cycle. GOSI's employee-withheld and
     * employer-owed shares both land in the same GOSI_PAYABLE liability
     * (both are ultimately owed to GOSI, just from different sources)
     * until a separate payment records the actual remittance.
     */
    /**
     * Debit lines for salary and employer GOSI, grouped by cost centre.
     *
     * @return array<int, array<string, mixed>>
     */
    private function payrollExpenseLines(PayrollRun $payrollRun, int $salaryAccountId, int $gosiAccountId): array
    {
        $groups = [];

        foreach ($payrollRun->items()->with('employee:id,cost_center_id')->get() as $item) {
            $key = (int) ($item->employee?->cost_center_id ?? 0);
            $groups[$key]['salary'] = ($groups[$key]['salary'] ?? 0) + (float) $item->gross_salary;
            $groups[$key]['gosi'] = ($groups[$key]['gosi'] ?? 0) + (float) $item->gosi_employer_contribution;
        }

        // Nothing tagged: keep the single untagged pair, so the entry is
        // identical to what older runs posted.
        if (count($groups) === 0 || (count($groups) === 1 && isset($groups[0]))) {
            return [
                ['account_id' => $salaryAccountId, 'debit' => $payrollRun->total_gross, 'memo' => $payrollRun->run_number],
                ['account_id' => $gosiAccountId, 'debit' => $payrollRun->total_gosi_employer],
            ];
        }

        ksort($groups);
        $lines = [];

        foreach ($groups as $costCenterId => $amounts) {
            $tag = $costCenterId > 0 ? ['cost_center_id' => $costCenterId] : [];
            $lines[] = ['account_id' => $salaryAccountId, 'debit' => round($amounts['salary'], 2), 'memo' => $payrollRun->run_number] + $tag;
            $lines[] = ['account_id' => $gosiAccountId, 'debit' => round($amounts['gosi'], 2)] + $tag;
        }

        return $lines;
    }

    public function postPayrollRun(PayrollRun $payrollRun): ?JournalEntry
    {
        $company = $payrollRun->company;
        $salaryExpense = $this->account($company, 'SALARY_EXPENSE');
        $gosiExpense = $this->account($company, 'GOSI_EXPENSE');
        $gosiPayable = $this->account($company, 'GOSI_PAYABLE');
        $salariesPayable = $this->account($company, 'SALARIES_PAYABLE');
        $deductionsPayable = $this->account($company, 'PAYROLL_DEDUCTIONS_PAYABLE');

        $this->requireAccounts([
            'SALARY_EXPENSE' => $salaryExpense,
            'GOSI_EXPENSE' => $gosiExpense,
            'GOSI_PAYABLE' => $gosiPayable,
            'SALARIES_PAYABLE' => $salariesPayable,
        ], 'payroll run');

        $totalGosi = (float) $payrollRun->total_gosi_employee + (float) $payrollRun->total_gosi_employer;

        // Salary and employer-GOSI cost is split by each employee's cost centre
        // (when one is set) so the cost-centre P&L carries payroll. The totals
        // and the balance are unchanged; employees without a cost centre stay
        // together on one untagged line, exactly as before.
        $lines = array_merge(
            $this->payrollExpenseLines($payrollRun, $salaryExpense->id, $gosiExpense->id),
            [
                ['account_id' => $gosiPayable->id, 'credit' => $totalGosi],
                ['account_id' => $salariesPayable->id, 'credit' => $payrollRun->total_net],
            ],
        );

        if ($payrollRun->total_other_deductions > 0 && $deductionsPayable) {
            $lines[] = ['account_id' => $deductionsPayable->id, 'credit' => $payrollRun->total_other_deductions];
        }

        // Loan instalments withheld from pay repay the "due from employees"
        // asset created when the loan was handed out.
        if ((float) $payrollRun->total_loan_deductions > 0) {
            $advances = $this->account($company, 'EMPLOYEE_ADVANCES');
            $this->requireAccounts(['EMPLOYEE_ADVANCES' => $advances], 'payroll run loan deductions');
            $lines[] = ['account_id' => $advances->id, 'credit' => $payrollRun->total_loan_deductions];
        }

        return $this->post($company, 'payroll_run', $payrollRun->id, __('Payroll run :number', ['number' => $payrollRun->run_number]), $payrollRun->pay_date, $lines);
    }

    /**
     * Audit finding PAYROLL-01: marking a run "paid" only flipped its
     * status — postPayrollRun() above credits SALARIES_PAYABLE at
     * approval, but nothing ever debited it back down when salaries were
     * actually paid out, and no bank/cash account was ever relieved
     * either. Salaries Payable sat on the books as a permanently
     * outstanding liability forever, the same class of bug GL-03 fixed
     * for document posting — except here there was no settlement call
     * at all, not just a mis-ordered one. Mirrors how postExpense()/
     * BillPayment already settle ACCOUNTS_PAYABLE against a chosen
     * bank/cash account.
     */
    public function postPayrollRunSettlement(PayrollRun $payrollRun, BankAccount $bankAccount): ?JournalEntry
    {
        $company = $payrollRun->company;
        $salariesPayable = $this->account($company, 'SALARIES_PAYABLE');
        $funding = $this->bankOrCashAccount($company, $bankAccount);

        $this->requireAccounts(['SALARIES_PAYABLE' => $salariesPayable, 'funding account' => $funding], 'payroll run settlement');

        if ((float) $payrollRun->total_net <= 0) {
            return null;
        }

        $lines = [
            ['account_id' => $salariesPayable->id, 'debit' => $payrollRun->total_net, 'memo' => $payrollRun->run_number],
            ['account_id' => $funding->id, 'credit' => $payrollRun->total_net],
        ];

        return $this->post($company, 'payroll_run_settlement', $payrollRun->id, __('Salaries paid for :number', ['number' => $payrollRun->run_number]), $payrollRun->paid_at ?? now(), $lines);
    }

    public function postEndOfServiceSettlement(EndOfServiceSettlement $settlement): ?JournalEntry
    {
        $company = $settlement->company;
        $name = $settlement->employee->full_name;
        $lines = [];

        // The gratuity: an expense against the end-of-service provision.
        if ((float) $settlement->gratuity_amount > 0) {
            $eosExpense = $this->account($company, 'EOS_EXPENSE');
            $eosProvision = $this->account($company, 'EOS_PROVISION');
            $this->requireAccounts(['EOS_EXPENSE' => $eosExpense, 'EOS_PROVISION' => $eosProvision], 'end-of-service settlement');

            $lines[] = ['account_id' => $eosExpense->id, 'debit' => $settlement->gratuity_amount, 'memo' => $name];
            $lines[] = ['account_id' => $eosProvision->id, 'credit' => $settlement->gratuity_amount];
        }

        // Pay for accrued, unused annual leave (Labor Law Art. 111): wages owed, so salaries expense and salaries payable.
        if ((float) $settlement->leave_amount > 0) {
            $salaryExpense = $this->account($company, 'SALARY_EXPENSE');
            $salariesPayable = $this->account($company, 'SALARIES_PAYABLE');
            $this->requireAccounts(['SALARY_EXPENSE' => $salaryExpense, 'SALARIES_PAYABLE' => $salariesPayable], 'unused leave payout');

            $lines[] = ['account_id' => $salaryExpense->id, 'debit' => $settlement->leave_amount, 'memo' => $name.' — '.__('unused leave')];
            $lines[] = ['account_id' => $salariesPayable->id, 'credit' => $settlement->leave_amount];
        }

        if ($lines === []) {
            return null;
        }

        return $this->post($company, 'end_of_service_settlement', $settlement->id, __('End-of-service settlement: :name', ['name' => $name]), $settlement->termination_date, $lines);
    }

    /**
     * A POS sale is paid in full at the point of sale (split across one
     * or more tender methods), so unlike postInvoiceIssued() there's no
     * Accounts Receivable leg — each payment method's own settlement
     * account is debited directly instead. Which account that is comes
     * from the company's own PaymentMode row for that method's code
     * when one exists (company-configurable — see PaymentMode::seed
     * Defaults()'s own doc block), falling back to the original
     * hardcoded three-way split (DEFAULT_CASH/POS_CARD_CLEARING/
     * DEFAULT_BANK) for a company that predates PaymentMode or never
     * seeded it. subtotal is already net of line-level discounts, so
     * it (not gross) is what's credited to revenue.
     */
    public function postPosSale(PosSale $sale): ?JournalEntry
    {
        $company = $sale->company;
        $revenue = $this->account($company, 'DEFAULT_SALES_REVENUE');
        $vatOutput = $this->account($company, 'VAT_OUTPUT');
        $cash = $this->account($company, 'DEFAULT_CASH');
        $cardClearing = $this->account($company, 'POS_CARD_CLEARING');
        $bank = $this->account($company, 'DEFAULT_BANK');

        $this->requireAccounts(['DEFAULT_SALES_REVENUE' => $revenue, 'VAT_OUTPUT' => $vatOutput], 'POS sale');

        $fallbackAccounts = ['cash' => $cash, 'card' => $cardClearing, 'other' => $bank];
        $paymentModes = PaymentMode::where('company_id', $company->id)->where('is_active', true)->get()->keyBy('code');
        $lines = [];

        foreach ($sale->payments as $payment) {
            $mode = $paymentModes->get($payment->method);
            $account = $mode?->linkedAccount ?? $fallbackAccounts[$payment->method] ?? $bank;

            if ($payment->method === \App\Services\Pos\GiftCardService::MODE_CODE) {
                // A gift card pays out of the liability booked when it was sold.
                $account = app(\App\Services\Pos\GiftCardService::class)->liabilityAccount($company);
            }

            $this->requireAccounts(['payment account' => $account], 'POS sale payment');
            $lines[] = ['account_id' => $account->id, 'debit' => $payment->amount, 'memo' => $sale->sale_number];
        }

        $lines[] = ['account_id' => $revenue->id, 'credit' => $sale->subtotal];

        if ($sale->vat_total > 0) {
            $lines[] = ['account_id' => $vatOutput->id, 'credit' => $sale->vat_total];
        }

        // Audit finding INV-02: a POS sale deducts stock for every
        // tracked-inventory line (PosSaleService::checkout()) but never
        // posted a matching COGS/Inventory Asset entry — Inventory Asset
        // stayed permanently overstated by the cost of every item ever
        // sold through the till, and POS sales silently contributed zero
        // cost of goods sold to the income statement. Mirrors
        // postInvoiceIssued()'s identical COGS block: standard cost
        // (purchase_price), only for lines whose stock was actually
        // deducted (track_inventory and a warehouse on the sale).
        if ($sale->warehouse_id) {
            $sale->loadMissing('items.item');
            $trackedLines = $sale->items->filter(fn ($line) => $line->item?->track_inventory);

            // FIFO companies cost the sale from the oldest cost layers, as an
            // invoice does — otherwise the layers never shrink and cost of
            // goods sold and Inventory drift away from the stock.
            if (\App\Services\Inventory\FifoCosting::enabled($company) && $trackedLines->isNotEmpty()) {
                $needs = [];
                foreach ($trackedLines as $line) {
                    $needs[$line->item_id] = ($needs[$line->item_id] ?? 0.0) + $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id);
                }
                $cogsAmount = app(\App\Services\Inventory\FifoCosting::class)->consumeUnits($company->id, 'pos_sale', $sale->id, $needs);
            } else {
                $cogsAmount = round((float) $trackedLines
                    ->sum(fn ($line) => $line->item->baseQuantityFor((float) $line->quantity, $line->unit_id) * (float) ($line->item->purchase_price ?? 0)), 2);
            }

            if ($cogsAmount > 0) {
                $cogs = $this->account($company, 'COGS_DEFAULT');
                $inventoryAsset = $this->account($company, 'INVENTORY_ASSET');
                $this->requireAccounts(['COGS_DEFAULT' => $cogs, 'INVENTORY_ASSET' => $inventoryAsset], 'POS sale (COGS)');

                $lines[] = ['account_id' => $cogs->id, 'debit' => $cogsAmount, 'memo' => __('Cost of goods sold for :number', ['number' => $sale->sale_number])];
                $lines[] = ['account_id' => $inventoryAsset->id, 'credit' => $cogsAmount];
            }
        }

        return $this->post($company, 'pos_sale', $sale->id, __('POS sale :number', ['number' => $sale->sale_number]), $sale->created_at, $lines);
    }

    /**
     * A POS return. The sale itself never touched Accounts Receivable (it was
     * paid at the till), so the usual credit-note entry — which credits AR —
     * would leave the walk-in customer's receivable permanently in credit.
     * This books the same credit note (source 'credit_note', so integrity and
     * VAT checks see it) but pays the customer back from the till/card/bank,
     * and puts returned stock back at standard cost like the sale took it out.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\PosSaleItem>  $returnedLines  sale lines with `return_quantity` set
     */
    public function postPosReturnCreditNote(CreditNote $creditNote, PosSale $sale, string $refundMethod, $returnedLines): ?JournalEntry
    {
        $company = $creditNote->company;
        $revenue = $this->account($company, 'DEFAULT_SALES_REVENUE');
        $vatOutput = $this->account($company, 'VAT_OUTPUT');
        $this->requireAccounts(['DEFAULT_SALES_REVENUE' => $revenue, 'VAT_OUTPUT' => $vatOutput], 'POS return');

        $mode = PaymentMode::where('company_id', $company->id)->where('is_active', true)->where('code', $refundMethod)->first();
        $refundAccount = $mode?->linkedAccount ?? match ($refundMethod) {
            'cash' => $this->account($company, 'DEFAULT_CASH'),
            'card' => $this->account($company, 'POS_CARD_CLEARING'),
            default => $this->account($company, 'DEFAULT_BANK'),
        };
        $this->requireAccounts(['refund account' => $refundAccount], 'POS return');

        $subtotal = round((float) $creditNote->subtotal, 2);
        $vatTotal = round((float) $creditNote->vat_total, 2);
        $lines = [
            ['account_id' => $revenue->id, 'debit' => $subtotal, 'memo' => $creditNote->credit_note_number],
            ['account_id' => $vatOutput->id, 'debit' => $vatTotal],
            ['account_id' => $refundAccount->id, 'credit' => round($subtotal + $vatTotal, 2)],
        ];

        if ($sale->warehouse_id) {
            // Returned units go back in at what they cost when the sale took
            // them out; on FIFO that is also the cost of the fresh layer they
            // re-enter as (see PosReturnService).
            $fifo = app(\App\Services\Inventory\FifoCosting::class);
            $cogsAmount = round((float) collect($returnedLines)
                ->filter(fn ($line) => $line->item?->track_inventory)
                ->sum(fn ($line) => $line->item->baseQuantityFor((float) $line->return_quantity, $line->unit_id)
                    * (\App\Services\Inventory\FifoCosting::enabled($company) ? ($fifo->unitCostOf('pos_sale', $sale->id, $line->item_id) ?? (float) ($line->item->purchase_price ?? 0)) : (float) ($line->item->purchase_price ?? 0))), 2);

            if ($cogsAmount > 0) {
                $cogs = $this->account($company, 'COGS_DEFAULT');
                $inventoryAsset = $this->account($company, 'INVENTORY_ASSET');
                $this->requireAccounts(['COGS_DEFAULT' => $cogs, 'INVENTORY_ASSET' => $inventoryAsset], 'POS return (COGS)');
                $lines[] = ['account_id' => $inventoryAsset->id, 'debit' => $cogsAmount, 'memo' => __('Stock returned for :number', ['number' => $creditNote->credit_note_number])];
                $lines[] = ['account_id' => $cogs->id, 'credit' => $cogsAmount];
            }
        }

        return $this->post($company, 'credit_note', $creditNote->id, __('Credit note :number (POS return of :sale)', ['number' => $creditNote->credit_note_number, 'sale' => $sale->sale_number]), $creditNote->issue_date, $lines);
    }

    /**
     * "add more... Card/POS Settlement workflow" — a card/POS sale's
     * gross amount sits in a clearing account (POS_CARD_CLEARING, or
     * whichever account the settled payment mode is mapped to) from the
     * moment it's rung up, since the money isn't actually in the bank
     * yet. This is the processor settling: the bank nets off its fee
     * (MDR) and VAT on that fee before depositing the rest, so the
     * clearing account is relieved for the FULL gross amount while the
     * bank only gains the net — the fee and its VAT are real costs,
     * booked here rather than silently absorbed into an unexplained gap
     * between what was sold and what landed in the bank.
     */
    public function postCardSettlement(CardSettlement $settlement): ?JournalEntry
    {
        $company = $settlement->company;
        $clearing = $settlement->paymentMode?->linkedAccount ?? $this->account($company, 'POS_CARD_CLEARING');
        $bank = $this->bankOrCashAccount($company, $settlement->bankAccount);
        $feeExpense = $this->account($company, 'CARD_PROCESSING_FEE_EXPENSE');
        $vatInput = $this->account($company, 'VAT_INPUT');

        $this->requireAccounts(['clearing account' => $clearing, 'bank account' => $bank], 'card settlement');

        $lines = [
            ['account_id' => $bank->id, 'debit' => $settlement->net_amount],
            ['account_id' => $clearing->id, 'credit' => $settlement->gross_amount],
        ];

        if ((float) $settlement->fee_amount > 0) {
            $this->requireAccounts(['CARD_PROCESSING_FEE_EXPENSE' => $feeExpense], 'card settlement fee');
            $lines[] = ['account_id' => $feeExpense->id, 'debit' => $settlement->fee_amount];
        }

        if ((float) $settlement->fee_vat_amount > 0) {
            $this->requireAccounts(['VAT_INPUT' => $vatInput], 'card settlement fee VAT');
            $lines[] = ['account_id' => $vatInput->id, 'debit' => $settlement->fee_vat_amount];
        }

        return $this->post($company, 'card_settlement', $settlement->id, __('Card settlement :reference', ['reference' => $settlement->reference ?: $settlement->settlement_date->toDateString()]), $settlement->settlement_date, $lines);
    }

    public function postExpense(Expense $expense): ?JournalEntry
    {
        $company = $expense->company;
        // An explicit per-transaction override always wins; otherwise the
        // expense's own category can carry its own default GL account
        // (e.g. Salaries -> 5350, Maintenance/Fuel/Project -> 5000 Cost
        // of Goods Sold/Direct Project Cost — see
        // ExpenseCategory.linked_account_id); only when neither is set
        // does it fall back to the global Operating Expenses default.
        $expenseAccount = $expense->account ?? $expense->category?->linkedAccount ?? $this->account($company, 'DEFAULT_OPERATING_EXPENSES');
        $vatInput = $this->account($company, 'VAT_INPUT');

        // Paid immediately from a financial account when one is chosen;
        // out of an employee's own cash advance when employee_id is set
        // (relieves Due from Employees instead of touching cash/bank
        // again — that cash already left the company when the advance
        // itself was paid out via postPaymentVoucher()); otherwise
        // recorded as an accrued payable, to be settled later by a
        // Payment Voucher referencing this expense.
        $bankAccount = $expense->bankAccount;
        $counterpart = $expense->employee_id
            ? $this->account($company, 'EMPLOYEE_ADVANCES')
            : ($bankAccount
                ? $this->bankOrCashAccount($company, $bankAccount)
                : $this->account($company, 'ACCOUNTS_PAYABLE'));

        $this->requireAccounts(['expense account' => $expenseAccount, 'counterpart' => $counterpart], 'expense');

        $lines = [];

        // A receipt split across categories debits each category's own
        // account for its net share (the splits always add up to the
        // expense's net amount); an unsplit expense keeps the single line.
        $splits = $expense->splits()->with('category.linkedAccount')->get();
        if ($splits->isNotEmpty()) {
            foreach ($splits as $split) {
                $lines[] = [
                    'account_id' => ($split->category?->linkedAccount ?? $expenseAccount)->id,
                    'debit' => $split->amount,
                    'memo' => $expense->vendor_name,
                    'cost_center_id' => $expense->cost_center_id,
                ];
            }
        } else {
            $lines[] = ['account_id' => $expenseAccount->id, 'debit' => $expense->amount, 'memo' => $expense->vendor_name, 'cost_center_id' => $expense->cost_center_id];
        }

        $lines[] = ['account_id' => $counterpart->id, 'credit' => $expense->amount + $expense->vat_amount];

        if ($expense->vat_amount > 0 && $vatInput) {
            $lines[] = ['account_id' => $vatInput->id, 'debit' => $expense->vat_amount];
        }

        return $this->post($company, 'expense', $expense->id, __('Expense: :description', ['description' => $expense->description]), $expense->expense_date, $lines);
    }

    /**
     * The revenue-side mirror of postExpense() — money received that
     * isn't tied to an invoice (see the Income model's docblock). Where
     * an unpaid Expense is an accrued payable (we owe it), unreceived
     * Income is an accrued receivable (we're owed it), so the two debit
     * the same side but the "no account chosen" fallback flips from
     * Accounts Payable to Accounts Receivable.
     */
    public function postIncome(Income $income): ?JournalEntry
    {
        $company = $income->company;
        $incomeAccount = $income->account ?? $this->account($company, 'OTHER_INCOME_DEFAULT');
        $vatOutput = $this->account($company, 'VAT_OUTPUT');

        $bankAccount = $income->bankAccount;
        $counterpart = $bankAccount
            ? $this->bankOrCashAccount($company, $bankAccount)
            : $this->account($company, 'ACCOUNTS_RECEIVABLE');

        $this->requireAccounts(['income account' => $incomeAccount, 'counterpart' => $counterpart], 'income');

        $lines = [
            ['account_id' => $counterpart->id, 'debit' => $income->amount + $income->vat_amount],
            ['account_id' => $incomeAccount->id, 'credit' => $income->amount, 'memo' => $income->payer_name],
        ];

        if ($income->vat_amount > 0 && $vatOutput) {
            $lines[] = ['account_id' => $vatOutput->id, 'credit' => $income->vat_amount];
        }

        return $this->post($company, 'income', $income->id, __('Income: :description', ['description' => $income->description]), $income->income_date, $lines);
    }

    public function postCustomsDeclaration(CustomsDeclaration $declaration): ?JournalEntry
    {
        $company = $declaration->company;
        $vatInputImports = $this->account($company, 'VAT_INPUT_IMPORTS');
        $customsPayable = $this->account($company, 'CUSTOMS_PAYABLE');
        $dutyExpense = $this->account($company, 'DEFAULT_OPERATING_EXPENSES');

        $this->requireAccounts(['CUSTOMS_PAYABLE' => $customsPayable], 'customs declaration');

        $lines = [];

        if ($declaration->vat_amount > 0 && $vatInputImports) {
            $lines[] = ['account_id' => $vatInputImports->id, 'debit' => $declaration->vat_amount, 'memo' => __('Import VAT')];
        }

        if ($declaration->customs_duty > 0 && $dutyExpense) {
            $lines[] = ['account_id' => $dutyExpense->id, 'debit' => $declaration->customs_duty, 'memo' => __('Customs duty')];
        }

        $lines[] = ['account_id' => $customsPayable->id, 'credit' => (float) $declaration->vat_amount + (float) $declaration->customs_duty];

        return $this->post(
            $company,
            'customs_declaration',
            $declaration->id,
            __('Customs declaration :number', ['number' => $declaration->declaration_number ?: '#'.$declaration->id]),
            $declaration->declaration_date,
            $lines
        );
    }

    /**
     * Reclassifies $capitalizedAmount of a customs declaration's duty — the
     * share attributable to tracked-inventory goods still on hand — from
     * the operating-expense account postCustomsDeclaration() originally
     * booked it to, over to Inventory Asset. A separate adjusting entry
     * (source_type 'customs_declaration_landed_cost') rather than a
     * reversal-and-repost of the original: the original entry stays intact
     * as the historical record of what was declared, this one records the
     * cost reallocation on top of it.
     */
    public function postLandedCostAllocation(CustomsDeclaration $declaration, float $capitalizedAmount): ?JournalEntry
    {
        $company = $declaration->company;

        if ($capitalizedAmount <= 0) {
            return null;
        }

        $inventoryAsset = $this->account($company, 'INVENTORY_ASSET');
        $expenseAccount = $this->account($company, 'DEFAULT_OPERATING_EXPENSES');
        $this->requireAccounts(['INVENTORY_ASSET' => $inventoryAsset, 'DEFAULT_OPERATING_EXPENSES' => $expenseAccount], 'customs declaration (landed cost allocation)');

        $lines = [
            ['account_id' => $inventoryAsset->id, 'debit' => $capitalizedAmount],
            ['account_id' => $expenseAccount->id, 'credit' => $capitalizedAmount],
        ];

        return $this->post(
            $company,
            'customs_declaration_landed_cost',
            $declaration->id,
            __('Landed cost allocated for customs declaration :number', ['number' => $declaration->declaration_number ?: '#'.$declaration->id]),
            $declaration->declaration_date,
            $lines
        );
    }

    // ---- Inventory ----------------------------------------------------

    public function postStockAdjustment(StockAdjustment $adjustment): ?JournalEntry
    {
        $company = $adjustment->company;
        $inventory = $this->account($company, 'INVENTORY_ASSET');
        $adjustmentAccount = $this->account($company, 'INVENTORY_ADJUSTMENT');

        $this->requireAccounts(['INVENTORY_ASSET' => $inventory, 'INVENTORY_ADJUSTMENT' => $adjustmentAccount], 'stock adjustment');

        // Audit finding INV-01: this valued the adjustment at the item's
        // SELLING price (unit_price) — inflating Inventory Asset (and the
        // offsetting adjustment account) by the item's whole margin on
        // every increase, and understating a write-off's real cost on
        // every decrease. Inventory is carried at cost; purchase_price is
        // the same standard-cost figure the Valuation report and every
        // other inventory-costing posting in this file already use.
        $value = round((float) $adjustment->quantity * (float) ($adjustment->item->purchase_price ?? 0), 2);

        // A write-down on a FIFO company uses up the oldest cost layers.
        if ($adjustment->type === 'decrease' && \App\Services\Inventory\FifoCosting::enabled($company)) {
            $value = app(\App\Services\Inventory\FifoCosting::class)
                ->consumeUnits($company->id, 'stock_adjustment', $adjustment->id, [$adjustment->item_id => (float) $adjustment->quantity]);
        }

        if ($value <= 0) {
            return null;
        }

        $lines = $adjustment->type === 'increase'
            ? [
                ['account_id' => $inventory->id, 'debit' => $value],
                ['account_id' => $adjustmentAccount->id, 'credit' => $value],
            ]
            : [
                ['account_id' => $adjustmentAccount->id, 'debit' => $value],
                ['account_id' => $inventory->id, 'credit' => $value],
            ];

        return $this->post($company, 'stock_adjustment', $adjustment->id, __('Stock adjustment: :item', ['item' => $adjustment->item->name]), $adjustment->date, $lines);
    }

    /**
     * Material issued from real inventory to a project (Projects module
     * Phase 2) genuinely reduces on-hand stock — unlike equipment/labour
     * project costs below, nothing else has already recorded this
     * consumption, so this is a real COGS/Inventory entry, the same pair
     * postInvoiceIssued() uses for a sold, stock-tracked item, valued the
     * same way (standard cost — purchase_price). Only posts when stock
     * actually moved (a warehouse was selected); a quantity issued with
     * no warehouse never touched Inventory, so there is nothing to
     * relieve.
     */
    public function postProjectMaterialIssue(ProjectMaterialIssue $issue): ?JournalEntry
    {
        if (! $issue->warehouse_id || (float) $issue->total <= 0) {
            return null;
        }

        $company = $issue->project->company;
        $cogs = $this->account($company, 'COGS_DEFAULT');
        $inventoryAsset = $this->account($company, 'INVENTORY_ASSET');
        $this->requireAccounts(['COGS_DEFAULT' => $cogs, 'INVENTORY_ASSET' => $inventoryAsset], 'project material issue');

        $lines = [
            ['account_id' => $cogs->id, 'debit' => (float) $issue->total, 'memo' => __('Material issued to :project', ['project' => $issue->project->name])],
            ['account_id' => $inventoryAsset->id, 'credit' => (float) $issue->total],
        ];

        return $this->post($company, 'project_material_issue', $issue->id, __('Material issue: :item', ['item' => $issue->item->name]), $issue->issued_at, $lines);
    }

    /**
     * Equipment deployment cost, approved timesheet labour cost, and
     * manual "Add cost" entries (Projects module Phases 1-2) all land in
     * a project's own ProjectCost ledger before this ever runs. None of
     * them is a NEW real expense — the machine's actual cost already
     * posts as depreciation (FixedAssetLifecycleService) and the
     * employee's actual wage already posts through Payroll; this is
     * purely an internal allocation that attributes part of an expense
     * already on the books to a specific project's Cost of Goods Sold,
     * for job-costing visibility. Crediting the contra account
     * INTERNAL_COST_RECOVERY instead of the original expense account
     * keeps the allocation visible both ways without ever changing net
     * income — the debit and credit sit on opposite sides of the same
     * P&L expense section, and its effect is always zero company-wide,
     * regardless of what (if anything) already recorded the same cost
     * elsewhere. That zero-net-income property is why this one posting
     * is safe to apply uniformly to every ProjectCost row, whatever
     * created it.
     */
    public function postProjectCostAllocation(ProjectCost $cost): ?JournalEntry
    {
        if ((float) $cost->amount <= 0) {
            return null;
        }

        $company = $cost->project->company;
        $cogs = $this->account($company, 'COGS_DEFAULT');
        $recovery = $this->account($company, 'INTERNAL_COST_RECOVERY');
        $this->requireAccounts(['COGS_DEFAULT' => $cogs, 'INTERNAL_COST_RECOVERY' => $recovery], 'project cost allocation');

        $lines = [
            ['account_id' => $cogs->id, 'debit' => (float) $cost->amount, 'memo' => __(':description — :project', ['description' => $cost->description, 'project' => $cost->project->name])],
            ['account_id' => $recovery->id, 'credit' => (float) $cost->amount],
        ];

        return $this->post($company, 'project_cost', $cost->id, __('Project cost allocated: :description', ['description' => $cost->description]), $cost->cost_date, $lines);
    }

    // ---- Cash & banks ----------------------------------------------------

    /**
     * Offsetting a customer's balance against the same party as a supplier:
     * no cash, just the supplier's payable down and the client's receivable
     * down by the same amount.
     */
    public function postContraSettlement(\App\Models\ContraSettlement $settlement): ?JournalEntry
    {
        $company = $settlement->company;
        $receivable = $this->receivableAccount($company, $settlement->client);
        $payable = $this->payableAccount($company, $settlement->supplier);

        $this->requireAccounts(['ACCOUNTS_RECEIVABLE' => $receivable, 'ACCOUNTS_PAYABLE' => $payable], 'contra settlement');

        return $this->post($company, 'contra_settlement', $settlement->id, __('Contra settlement :ref — :client / :supplier', [
            'ref' => $settlement->reference(), 'client' => $settlement->client->name, 'supplier' => $settlement->supplier->name,
        ]), $settlement->date, [
            ['account_id' => $payable->id, 'debit' => $settlement->amount, 'memo' => $settlement->supplier->name],
            ['account_id' => $receivable->id, 'credit' => $settlement->amount, 'memo' => $settlement->client->name],
        ]);
    }

    public function postBankTransfer(BankTransfer $transfer): ?JournalEntry
    {
        $company = $transfer->company;
        $from = $transfer->fromAccount;
        $to = $transfer->toAccount;
        $fee = round((float) $transfer->fee_amount, 2);

        if (! $from || ! $to) {
            return null;
        }

        $fromAccount = $this->bankOrCashAccount($company, $from);
        $toAccount = $this->bankOrCashAccount($company, $to);

        $this->requireAccounts(['from account' => $fromAccount, 'to account' => $toAccount], 'bank transfer');

        // Money moves between the two ledger accounts whenever they differ
        // (every bank and cash account has its own) — including advances to
        // and returns from a site custody account. The one exception is a
        // same-type movement touching an owner's personal account (cash to
        // the owner's own cash): that is a drawing, which the home-expense
        // reclassification handles, so it posts nothing here. A fee is a
        // real expense either way.
        $personalSameType = ($from->is_personal || $to->is_personal) && $from->type === $to->type;
        $moves = ! $personalSameType && $fromAccount->id !== $toAccount->id;

        if (! $moves && $fee <= 0) {
            return null;
        }

        $lines = [];

        if ($moves) {
            $lines[] = ['account_id' => $toAccount->id, 'debit' => $transfer->amount];
        }

        if ($fee > 0) {
            // The bank's charge for making the transfer: an expense paid out
            // of the sending account on top of the amount that arrives.
            $feeExpense = $this->account($company, 'CARD_PROCESSING_FEE_EXPENSE') ?? $this->account($company, 'DEFAULT_OPERATING_EXPENSES');
            $this->requireAccounts(['bank charges expense' => $feeExpense], 'bank transfer fee');
            $lines[] = ['account_id' => $feeExpense->id, 'debit' => $fee, 'memo' => __('Bank transfer fee')];
        }

        $lines[] = ['account_id' => $fromAccount->id, 'credit' => round(($moves ? (float) $transfer->amount : 0.0) + $fee, 2)];

        return $this->post($company, 'bank_transfer', $transfer->id, __('Transfer :from -> :to', ['from' => $from->name, 'to' => $to->name]), $transfer->date, $lines);
    }

    /**
     * "Add a 'Record SADAD Payment' button. It must generate the Netting
     * Journal Entry (Debit VAT Output / Credit VAT Input)..." — every
     * invoice/bill/expense keeps posting its own VAT into VAT_OUTPUT/
     * VAT_INPUT continuously, so those two accounts' GL balances just
     * accumulate quarter after quarter with nothing ever relieving them
     * once a return is actually filed and settled. This is that relief:
     * posted once per period (called from
     * VatReturnPeriodController::recordSadadPayment(), guarded there
     * against running twice, the same idempotency pattern as
     * BankAccountController::transferGlOpeningBalance()) for exactly
     * VatReturnPeriod::nettingAmount() — this period's own recoverable
     * input tax plus whatever credit was brought forward from the period
     * before it (itself unconsumed input tax still sitting in
     * VAT_INPUT), capped at this period's output tax. What's left in
     * VAT_OUTPUT afterwards is exactly amount_payable, ready to be paid
     * down by postVatReturnSadadPayment() below.
     */
    public function postVatReturnNetting(VatReturnPeriod $period): ?JournalEntry
    {
        $company = $period->company;
        $vatOutput = $this->account($company, 'VAT_OUTPUT');
        $vatInput = $this->account($company, 'VAT_INPUT');
        $this->requireAccounts(['VAT_OUTPUT' => $vatOutput, 'VAT_INPUT' => $vatInput], 'VAT return netting');

        $amount = round($period->nettingAmount(), 2);

        if ($amount <= self::TOLERANCE) {
            return null;
        }

        return $this->post($company, 'vat_return_netting', $period->id, __('VAT return :from to :to — input tax netted against output tax', ['from' => $period->period_start->toDateString(), 'to' => $period->period_end->toDateString()]), $period->period_end, [
            ['account_id' => $vatOutput->id, 'debit' => $amount],
            ['account_id' => $vatInput->id, 'credit' => $amount],
        ]);
    }

    /**
     * The actual cash remitted to ZATCA via SADAD for a filed period —
     * can be split across more than one payment (see
     * VatReturnPeriod::remainingBalance()), same shape as a Bill's own
     * settlement: debits down what postVatReturnNetting() left in
     * VAT_OUTPUT, credits the bank account the payment actually left
     * from.
     */
    public function postVatReturnSadadPayment(VatReturnPeriodPayment $payment): ?JournalEntry
    {
        $period = $payment->vatReturnPeriod;
        $company = $period->company;
        $vatOutput = $this->account($company, 'VAT_OUTPUT');
        $bank = $this->bankOrCashAccount($company, $payment->bankAccount);
        $this->requireAccounts(['VAT_OUTPUT' => $vatOutput, 'bank account' => $bank], 'VAT return SADAD payment');

        return $this->post($company, 'vat_return_payment', $payment->id, __('SADAD payment for VAT return :from to :to', ['from' => $period->period_start->toDateString(), 'to' => $period->period_end->toDateString()]), $payment->paid_at, [
            ['account_id' => $vatOutput->id, 'debit' => $payment->amount, 'memo' => $payment->reference],
            ['account_id' => $bank->id, 'credit' => $payment->amount],
        ]);
    }
}
