<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankRule;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Accounting\BankRuleApplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class BankRuleController extends Controller
{
    public function index()
    {
        return view('user.bank-rules.index', [
            'rules' => BankRule::with(['account', 'bankAccount'])->orderBy('id')->get(),
            'accounts' => Auth::user()->company->accounts()->where('is_active', true)->orderBy('code')->get(),
            'bankAccounts' => BankAccount::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'contains' => ['required', 'string', 'min:2', 'max:120'],
            'direction' => ['required', Rule::in(['any', 'in', 'out'])],
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'memo' => ['nullable', 'string', 'max:255'],
            'auto_apply' => ['nullable', 'boolean'],
        ]);
        $data['auto_apply'] = $request->boolean('auto_apply');

        $rule = BankRule::create($data);
        AuditLog::record('bank_rule.create', $rule, __('Created bank rule ":name"', ['name' => $rule->name]));

        return back()->with('status', __('Bank rule saved.'));
    }

    public function toggle(BankRule $bankRule): RedirectResponse
    {
        $bankRule->update(['is_active' => ! $bankRule->is_active]);

        return back()->with('status', $bankRule->is_active ? __('Rule enabled.') : __('Rule disabled.'));
    }

    public function destroy(BankRule $bankRule): RedirectResponse
    {
        AuditLog::record('bank_rule.delete', null, __('Deleted bank rule ":name"', ['name' => $bankRule->name]));
        $bankRule->delete();

        return back()->with('status', __('Bank rule deleted.'));
    }

    public function apply(BankReconciliation $bankReconciliation, BankRuleApplier $applier): RedirectResponse
    {
        abort_if($bankReconciliation->status !== 'in_progress', 422, __('This reconciliation is already completed.'));

        $result = $applier->apply($bankReconciliation);

        $redirect = back()->with('status', __(':count statement line(s) posted by bank rules.', ['count' => $result['applied']]));

        return $result['failed'] ? $redirect->withErrors(['rules' => __(':count line(s) could not be posted: :reason', ['count' => count($result['failed']), 'reason' => reset($result['failed'])])]) : $redirect;
    }

    public function splitForm(BankStatementLine $bankStatementLine)
    {
        $this->ensureSplittable($bankStatementLine);

        return view('user.bank-rules.split', [
            'line' => $bankStatementLine->load('reconciliation'),
            'accounts' => Auth::user()->company->accounts()->where('is_active', true)->orderBy('code')->get(),
        ]);
    }

    /**
     * Books one statement line across several accounts (e.g. a bank
     * debit covering a fee, VAT on the fee and a loan instalment): one
     * manual journal with a single bank-side line for the full amount and
     * one counter line per split, then matches the line to the bank side.
     */
    public function split(Request $request, BankStatementLine $bankStatementLine, LedgerPostingService $ledger): RedirectResponse
    {
        $this->ensureSplittable($bankStatementLine);
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'splits' => ['required', 'array', 'min:2', 'max:20'],
            'splits.*.account_id' => ['required', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'splits.*.amount' => ['required', 'numeric', 'gt:0'],
            'splits.*.memo' => ['nullable', 'string', 'max:255'],
        ]);

        $total = round(abs((float) $bankStatementLine->amount), 2);
        $sum = round(array_sum(array_map(fn ($r) => (float) $r['amount'], $data['splits'])), 2);

        if (abs($sum - $total) > 0.004) {
            return back()->withInput()->withErrors(['splits' => __('The split amounts total :sum but the statement line is :total.', ['sum' => number_format($sum, 2), 'total' => number_format($total, 2)])]);
        }

        $incoming = (float) $bankStatementLine->amount > 0;
        $company = Auth::user()->company;
        $bank = $bankStatementLine->reconciliation->bankAccount;
        $bankGl = $bank->glAccount();

        $lines = [['account_id' => $bankGl->id, 'debit' => $incoming ? $total : 0, 'credit' => $incoming ? 0 : $total, 'memo' => $bankStatementLine->description]];
        foreach ($data['splits'] as $row) {
            $amount = round((float) $row['amount'], 2);
            $lines[] = ['account_id' => (int) $row['account_id'], 'debit' => $incoming ? 0 : $amount, 'credit' => $incoming ? $amount : 0, 'memo' => $row['memo'] ?? null];
        }

        try {
            $entry = $ledger->postManual($company, '[Split] '.trim((string) $bankStatementLine->description), $bankStatementLine->date, $lines);
        } catch (\App\Exceptions\PeriodLockedException|\InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['splits' => $e->getMessage()]);
        }

        $bankLine = JournalEntryLine::where('journal_entry_id', $entry->id)->where('account_id', $bankGl->id)->first();
        $bankStatementLine->update(['matched_type' => 'journal_entry_line', 'matched_id' => $bankLine->id]);

        AuditLog::record('bank_statement_line.split', $entry, __('Split statement line ":line" across :count accounts', ['line' => $bankStatementLine->description, 'count' => count($data['splits'])]));

        return redirect()->route('app.bank-reconciliations.show', $bankStatementLine->bank_reconciliation_id)->with('status', __('Statement line split and posted.'));
    }

    private function ensureSplittable(BankStatementLine $line): void
    {
        abort_if($line->reconciliation->status !== 'in_progress', 422, __('This reconciliation is already completed.'));
        abort_if($line->isMatched(), 422, __('This line is already matched — undo the match first.'));
    }
}
