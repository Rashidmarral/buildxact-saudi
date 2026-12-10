<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankRule;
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
}
