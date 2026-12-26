<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountRetirementException;
use App\Exceptions\PeriodLockedException;
use App\Models\Account;
use App\Models\AccountMerge;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\PendingManualJournalEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Account Merge & Retirement (AMR).
 *
 * Merge is not delete: each source account's net balance is reclassified into
 * the target by ONE auto-generated journal (history is never edited), the
 * configuration that points at the source (mappings, party sub-accounts,
 * defaults) is re-pointed to the target so future postings land there, and the
 * source is retired (status "merged", hidden from pickers, not postable) but
 * stays in every report and drill-down. It is undone only by a compensating
 * journal (reverseMerge()), never by deleting the merge.
 *
 * Retire is the primitive for a zero-balance account that has postings and so
 * can't be deactivated or deleted.
 */
class AccountRetirementService
{
    /** Source types the posting engine lets through to a retired account. */
    public const EXEMPT_SOURCE_TYPES = ['account_merge', 'account_merge_reversal'];

    /**
     * Configuration that follows a merge to the target: [table, column].
     * Posted documents (expenses, vouchers, bill lines, …) deliberately keep
     * their own account — that is history; the posting engine redirects any
     * later repost to the target (see LedgerPostingService::redirectRetiredAccounts()).
     */
    private const REPOINT = [
        ['account_mappings', 'account_id'],
        ['account_mapping_branch_overrides', 'account_id'],
        ['clients', 'account_id'],
        ['suppliers', 'account_id'],
        ['expense_categories', 'linked_account_id'],
        ['payment_modes', 'linked_account_id'],
        ['recurring_expenses', 'account_id'],
        ['recurring_journal_entry_lines', 'account_id'],
        ['amortization_schedules', 'balance_account_id'],
        ['amortization_schedules', 'target_account_id'],
        ['amortization_schedules', 'overflow_account_id'],
    ];

    public function __construct(private LedgerPostingService $ledger) {}

    // ---- Preview / validation ------------------------------------------

    /**
     * Everything the confirmation screen shows, and every reason the merge
     * can't go ahead.
     *
     * @param  array<int, int>  $sourceIds
     * @return array{sources: Collection, target: ?Account, nets: array<int,float>, net: float, lines: array, blockers: array<int,string>, warnings: array<int,string>, references: array<string,int>, children: int}
     */
    public function previewMerge(Company $company, array $sourceIds, ?int $targetId): array
    {
        $sourceIds = array_values(array_unique(array_map('intval', $sourceIds)));
        $sources = Account::where('company_id', $company->id)->whereIn('id', $sourceIds)->orderBy('code')->get();
        $target = $targetId ? Account::where('company_id', $company->id)->find($targetId) : null;
        $blockers = [];
        $warnings = [];

        if ($sources->isEmpty()) {
            $blockers[] = __('Choose at least one account to merge.');
        }
        if ($sources->count() !== count($sourceIds)) {
            $blockers[] = __('One of the selected accounts was not found in this company.');
        }
        if (! $target) {
            $blockers[] = __('Choose the account to keep (the target).');
        }

        $nets = $this->netBalances($sources->pluck('id')->all());
        $total = 0.0;
        $lines = [];

        foreach ($sources as $source) {
            $net = $nets[$source->id] ?? 0.0;
            $total += $net;

            foreach ($this->sourceBlockers($source, $company) as $message) {
                $blockers[] = $message;
            }
            if ($target) {
                if ($source->id === $target->id) {
                    $blockers[] = __('An account cannot be merged into itself.');
                }
                if ($source->type !== $target->type || $source->normal_balance !== $target->normal_balance) {
                    $blockers[] = __(':source (:stype / :snb) cannot be merged into :target (:ttype / :tnb) — both must be the same account type and normal balance.', [
                        'source' => $source->code, 'stype' => $source->type, 'snb' => $source->normal_balance,
                        'target' => $target->code, 'ttype' => $target->type, 'tnb' => $target->normal_balance,
                    ]);
                }
            }
            if (abs($net) >= 0.005) {
                $lines[] = ['account' => $source, 'debit' => $net < 0 ? abs($net) : 0.0, 'credit' => $net > 0 ? $net : 0.0];
            }
        }

        if ($target) {
            if ($target->isRetiredOrMerged() || ! $target->is_active) {
                $blockers[] = __('The target account :code is not active, so it cannot receive the balance.', ['code' => $target->code]);
            }
            if (abs($total) >= 0.005) {
                $lines[] = ['account' => $target, 'debit' => $total > 0 ? $total : 0.0, 'credit' => $total < 0 ? abs($total) : 0.0];
            }
        }

        $references = $this->countReferences($sources->pluck('id')->all());
        $children = Account::where('company_id', $company->id)->whereIn('parent_account_id', $sources->pluck('id'))->whereNotIn('id', $sources->pluck('id'))->count();

        if ($lines && $company->accounting_lock_date && Carbon::today()->lte($company->accounting_lock_date)) {
            $blockers[] = __('The books are locked through :date, so the reclass journal cannot be dated today. Move the lock date forward first.', ['date' => $company->accounting_lock_date->format('Y-m-d')]);
        }

        return [
            'sources' => $sources, 'target' => $target, 'net' => round($total, 2), 'lines' => $lines,
            'nets' => $nets, 'blockers' => array_values(array_unique($blockers)), 'warnings' => $warnings,
            'references' => $references, 'children' => $children,
        ];
    }

    /** @return array<int, string> */
    private function sourceBlockers(Account $source, Company $company): array
    {
        $out = [];
        if ($source->is_system) {
            $out[] = __(':code is a system account and cannot be retired or merged away (it can be the target).', ['code' => $source->code]);
        }
        if ($source->isRetiredOrMerged()) {
            $out[] = __(':code is already retired.', ['code' => $source->code]);
        }
        if (DB::table('bank_accounts')->where('account_id', $source->id)->exists()) {
            $out[] = __(':code is the ledger account of a bank/cash account — retire the bank account instead.', ['code' => $source->code]);
        }
        if ($this->hasPendingManualJournal($company, $source->id)) {
            $out[] = __(':code is used by a manual journal entry awaiting approval — approve or reject it first.', ['code' => $source->code]);
        }

        return $out;
    }

    private function hasPendingManualJournal(Company $company, int $accountId): bool
    {
        return PendingManualJournalEntry::where('company_id', $company->id)->where('status', 'pending_approval')->get()
            ->contains(fn ($entry) => collect($entry->lines)->contains(fn ($line) => (int) ($line['account_id'] ?? 0) === $accountId));
    }

    /** @return array<int, float> account id => debit minus credit */
    private function netBalances(array $accountIds): array
    {
        if (! $accountIds) {
            return [];
        }

        return DB::table('journal_entry_lines')->whereIn('account_id', $accountIds)
            ->selectRaw('account_id, SUM(debit) - SUM(credit) as net')->groupBy('account_id')->pluck('net', 'account_id')
            ->map(fn ($v) => round((float) $v, 2))->all();
    }

    /** @return array<string, int> */
    private function countReferences(array $accountIds): array
    {
        $counts = [];
        foreach (self::REPOINT as [$table, $column]) {
            $n = DB::table($table)->whereIn($column, $accountIds ?: [0])->count();
            if ($n > 0) {
                $counts[$table] = $n;
            }
        }

        return $counts;
    }

    // ---- Merge ----------------------------------------------------------

    public function merge(Company $company, array $sourceIds, int $targetId, string $reason, ?Carbon $date = null): AccountMerge
    {
        $date = ($date ?? Carbon::today())->startOfDay();

        return DB::transaction(function () use ($company, $sourceIds, $targetId, $reason, $date) {
            // Serialise against a concurrent merge/posting touching these accounts.
            Account::where('company_id', $company->id)->whereIn('id', array_merge($sourceIds, [$targetId]))->lockForUpdate()->get();

            $preview = $this->previewMerge($company, $sourceIds, $targetId);
            if ($preview['blockers']) {
                throw new AccountRetirementException($preview['blockers'][0]);
            }
            /** @var Account $target */
            $target = $preview['target'];

            $merge = AccountMerge::create([
                'company_id' => $company->id, 'operation' => AccountMerge::OP_MERGE, 'target_account_id' => $target->id,
                'merge_date' => $date, 'reason' => $reason, 'status' => 'completed', 'created_by' => Auth::id(),
            ]);

            foreach ($preview['sources'] as $source) {
                $merge->sources()->create([
                    'account_id' => $source->id, 'net_balance' => $preview['nets'][$source->id] ?? 0.0,
                    'prior_state' => $source->only(['status', 'is_active', 'is_postable', 'is_visible_in_pickers', 'merged_into_account_id', 'retired_at', 'retired_by', 'retire_reason']),
                ]);
            }

            if ($preview['lines']) {
                $lines = array_map(fn ($l) => [
                    'account_id' => $l['account']->id, 'debit' => $l['debit'], 'credit' => $l['credit'],
                    'memo' => __('Merge of accounts into :code', ['code' => $target->code]),
                ], $preview['lines']);

                try {
                    $entry = $this->ledger->post($company, 'account_merge', $merge->id,
                        __('Account merge into :code — :name', ['code' => $target->code, 'name' => $target->name]), $date, $lines);
                } catch (PeriodLockedException $e) {
                    throw new AccountRetirementException($e->getMessage());
                }
                $merge->update(['journal_entry_id' => $entry?->id]);
            }

            $repointed = [];
            foreach ($preview['sources'] as $source) {
                foreach (self::REPOINT as [$table, $column]) {
                    foreach (DB::table($table)->where($column, $source->id)->pluck('id') as $rowId) {
                        $repointed[] = ['table' => $table, 'column' => $column, 'id' => $rowId, 'from' => $source->id, 'to' => $target->id];
                    }
                    DB::table($table)->where($column, $source->id)->update([$column => $target->id]);
                }
                // Child accounts of a merged account move up to the target.
                foreach (Account::where('parent_account_id', $source->id)->whereNotIn('id', $preview['sources']->pluck('id'))->pluck('id') as $childId) {
                    $repointed[] = ['table' => 'accounts', 'column' => 'parent_account_id', 'id' => $childId, 'from' => $source->id, 'to' => $target->id];
                    DB::table('accounts')->where('id', $childId)->update(['parent_account_id' => $target->id]);
                }
                if ($target->parent_account_id === $source->id) {
                    $repointed[] = ['table' => 'accounts', 'column' => 'parent_account_id', 'id' => $target->id, 'from' => $source->id, 'to' => $source->parent_account_id];
                    DB::table('accounts')->where('id', $target->id)->update(['parent_account_id' => $source->parent_account_id]);
                }
                $this->markRetired($source, Account::STATUS_MERGED, $reason, $target->id);
            }
            $merge->update(['repointed' => $repointed]);

            AuditLog::record('account.merge', $target, __('Merged :sources into :code — :name (:amount net moved)', [
                'sources' => $preview['sources']->pluck('code')->implode(', '), 'code' => $target->code, 'name' => $target->name, 'amount' => number_format($preview['net'], 2),
            ]));

            return $merge;
        });
    }

    // ---- Retire / reactivate -------------------------------------------

    /** @param  array<int,int>  $accountIds */
    public function retire(Company $company, array $accountIds, string $reason): AccountMerge
    {
        return DB::transaction(function () use ($company, $accountIds, $reason) {
            $accounts = Account::where('company_id', $company->id)->whereIn('id', $accountIds)->lockForUpdate()->get();
            if ($accounts->isEmpty() || $accounts->count() !== count(array_unique($accountIds))) {
                throw new AccountRetirementException(__('Choose at least one account to retire.'));
            }
            $nets = $this->netBalances($accounts->pluck('id')->all());

            foreach ($accounts as $account) {
                foreach ($this->sourceBlockers($account, $company) as $message) {
                    throw new AccountRetirementException($message);
                }
                if (abs($nets[$account->id] ?? 0.0) >= 0.005) {
                    throw new AccountRetirementException(__(':code still has a balance of :amount — merge it into another account instead, or clear it first.', ['code' => $account->code, 'amount' => number_format(abs($nets[$account->id]), 2)]));
                }
                if ($company->accountMappings()->where('account_id', $account->id)->exists() || DB::table('account_mapping_branch_overrides')->where('account_id', $account->id)->exists()) {
                    throw new AccountRetirementException(__(':code is used in an account mapping — repoint the mapping first.', ['code' => $account->code]));
                }
                if (DB::table('clients')->where('account_id', $account->id)->exists() || DB::table('suppliers')->where('account_id', $account->id)->exists()) {
                    throw new AccountRetirementException(__(':code is a customer/supplier ledger account still in use — merge it into the right account instead.', ['code' => $account->code]));
                }
                if (Account::where('parent_account_id', $account->id)->where('status', 'active')->exists()) {
                    throw new AccountRetirementException(__(':code has active child accounts — move or retire them first.', ['code' => $account->code]));
                }
            }

            $merge = AccountMerge::create([
                'company_id' => $company->id, 'operation' => AccountMerge::OP_RETIRE, 'merge_date' => Carbon::today(),
                'reason' => $reason, 'status' => 'completed', 'created_by' => Auth::id(),
            ]);
            foreach ($accounts as $account) {
                $merge->sources()->create([
                    'account_id' => $account->id, 'net_balance' => 0,
                    'prior_state' => $account->only(['status', 'is_active', 'is_postable', 'is_visible_in_pickers', 'merged_into_account_id', 'retired_at', 'retired_by', 'retire_reason']),
                ]);
                $this->markRetired($account, Account::STATUS_RETIRED, $reason, null);
                AuditLog::record('account.retire', $account, __('Retired account :code — :name', ['code' => $account->code, 'name' => $account->name]));
            }

            return $merge;
        });
    }

    /** Brings a plainly retired account back; a merged one can only come back by reversing its merge. */
    public function reactivate(Account $account): void
    {
        if ($account->status === Account::STATUS_MERGED) {
            throw new AccountRetirementException(__('This account was merged into another — reverse the merge to restore it.'));
        }
        if ($account->status !== Account::STATUS_RETIRED) {
            throw new AccountRetirementException(__('This account is not retired.'));
        }

        DB::transaction(function () use ($account) {
            $this->restoreAccount($account, null);
            AccountMerge::where('company_id', $account->company_id)->where('operation', AccountMerge::OP_RETIRE)->where('status', 'completed')
                ->whereHas('sources', fn ($q) => $q->where('account_id', $account->id))->get()
                ->each(function (AccountMerge $m) use ($account) {
                    // The record covers a batch; it is only "reversed" once none of its accounts is still retired.
                    if (! $m->sources()->whereHas('account', fn ($q) => $q->where('status', Account::STATUS_RETIRED)->where('id', '!=', $account->id))->exists()) {
                        $m->update(['status' => 'reversed', 'reversed_by' => Auth::id(), 'reversed_at' => now()]);
                    }
                });
            AuditLog::record('account.reactivate', $account, __('Reactivated retired account :code — :name', ['code' => $account->code, 'name' => $account->name]));
        });
    }

    // ---- Reverse a merge -------------------------------------------------

    public function reverseMerge(AccountMerge $merge, string $reason): AccountMerge
    {
        return DB::transaction(function () use ($merge, $reason) {
            $merge = AccountMerge::whereKey($merge->id)->lockForUpdate()->firstOrFail();
            $company = $merge->company ?? Company::findOrFail($merge->company_id);

            if ($merge->operation !== AccountMerge::OP_MERGE || $merge->status !== 'completed') {
                throw new AccountRetirementException(__('Only a completed merge can be reversed.'));
            }
            $target = Account::where('company_id', $merge->company_id)->find($merge->target_account_id);
            if (! $target || ! $target->is_active || $target->isRetiredOrMerged()) {
                throw new AccountRetirementException(__('The account the balance was merged into is no longer active, so this merge cannot be reversed.'));
            }

            $reversal = null;
            if ($merge->journal_entry_id) {
                $original = $merge->journalEntry()->with('lines')->first();
                $lines = $original->lines->map(fn ($l) => [
                    'account_id' => $l->account_id, 'debit' => (float) $l->credit, 'credit' => (float) $l->debit,
                    'memo' => __('Reversal of account merge'),
                ])->all();

                try {
                    $reversal = $this->ledger->post($company, 'account_merge_reversal', $merge->id,
                        __('Reversal of account merge into :code', ['code' => $target->code]), Carbon::today(), $lines);
                } catch (PeriodLockedException $e) {
                    throw new AccountRetirementException($e->getMessage());
                }
            }

            foreach ($merge->sources as $source) {
                $account = Account::where('company_id', $merge->company_id)->find($source->account_id);
                if ($account) {
                    $this->restoreAccount($account, $source->prior_state);
                }
            }

            foreach ($merge->repointed ?? [] as $ref) {
                // Only rows still holding the value the merge gave them are put back;
                // anything the user changed since is left alone.
                $query = DB::table($ref['table'])->where('id', $ref['id']);
                $ref['to'] === null ? $query->whereNull($ref['column']) : $query->where($ref['column'], $ref['to']);
                $query->update([$ref['column'] => $ref['from']]);
            }

            $merge->update([
                'status' => 'reversed', 'reversed_by' => Auth::id(), 'reversed_at' => now(),
                'reversal_reason' => $reason, 'reversal_journal_entry_id' => $reversal?->id,
            ]);

            AuditLog::record('account.merge_reverse', $target, __('Reversed account merge into :code — :name', ['code' => $target->code, 'name' => $target->name]));

            return $merge;
        });
    }

    // ---- State helpers ---------------------------------------------------

    private function markRetired(Account $account, string $status, string $reason, ?int $mergedInto): void
    {
        $account->forceFill([
            'status' => $status, 'is_active' => false, 'is_postable' => false, 'is_visible_in_pickers' => false,
            'merged_into_account_id' => $mergedInto, 'retired_at' => now(), 'retired_by' => Auth::id(), 'retire_reason' => $reason,
        ])->save();
    }

    private function restoreAccount(Account $account, ?array $prior): void
    {
        $prior ??= ['status' => Account::STATUS_ACTIVE, 'is_active' => true, 'is_postable' => true, 'is_visible_in_pickers' => true,
            'merged_into_account_id' => null, 'retired_at' => null, 'retired_by' => null, 'retire_reason' => null];

        $account->forceFill($prior)->save();
    }
}
