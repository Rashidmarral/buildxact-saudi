<?php

namespace App\Services\Accounting;

use App\Exceptions\PeriodLockedException;
use App\Models\AuditLog;
use App\Models\BankReconciliation;
use App\Models\BankRule;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use InvalidArgumentException;

class BankRuleApplier
{
    public function __construct(private LedgerPostingService $ledger) {}

    /**
     * Posts a manual journal (bank GL vs the rule's account) for each
     * still-unmatched statement line a rule recognises, and matches the
     * line to the bank-side journal line it just created.
     *
     * @return array{applied:int, failed:array<int,string>}
     */
    public function apply(BankReconciliation $reconciliation, bool $autoOnly = false): array
    {
        $reconciliation->loadMissing('bankAccount');
        $bank = $reconciliation->bankAccount;
        $company = $bank->company ?? \App\Models\Company::findOrFail($reconciliation->company_id);

        $rules = BankRule::with('account')->where('is_active', true)
            ->when($autoOnly, fn ($q) => $q->where('auto_apply', true))
            ->orderBy('id')->get();

        $applied = 0;
        $failed = [];

        if ($rules->isEmpty()) {
            return compact('applied', 'failed');
        }

        $bankGl = $bank->glAccount();

        foreach ($reconciliation->lines()->whereNull('matched_type')->get() as $line) {
            $rule = $rules->first(fn (BankRule $r) => $r->matches($line, $bank->id));

            if (! $rule || ! $rule->account?->is_active) {
                continue;
            }

            $amount = round(abs((float) $line->amount), 2);
            $incoming = (float) $line->amount > 0;
            $memo = $rule->memo ?: $rule->name;

            try {
                $entry = $this->ledger->postManual(
                    $company,
                    '['.$rule->name.'] '.trim((string) $line->description),
                    $line->date,
                    [
                        ['account_id' => $incoming ? $bankGl->id : $rule->account_id, 'debit' => $amount, 'credit' => 0, 'memo' => $memo],
                        ['account_id' => $incoming ? $rule->account_id : $bankGl->id, 'debit' => 0, 'credit' => $amount, 'memo' => $memo],
                    ]
                );
            } catch (PeriodLockedException|InvalidArgumentException $e) {
                $failed[$line->id] = $e->getMessage();

                continue;
            }

            $bankLine = JournalEntryLine::where('journal_entry_id', $entry->id)->where('account_id', $bankGl->id)->first();
            $line->update(['matched_type' => 'journal_entry_line', 'matched_id' => $bankLine->id]);
            $rule->increment('applied_count');
            $applied++;

            AuditLog::record('bank_rule.apply', $entry, __('Bank rule ":rule" posted statement line ":line" to :account', [
                'rule' => $rule->name, 'line' => $line->description, 'account' => $rule->account->name,
            ]));
        }

        return compact('applied', 'failed');
    }
}
