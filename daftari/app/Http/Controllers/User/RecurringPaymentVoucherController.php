<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\RecurringPaymentVoucher;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class RecurringPaymentVoucherController extends Controller
{
    use ResolvesPerPage;

    public function index(Request $request)
    {
        $recurring = RecurringPaymentVoucher::with(['supplier', 'bankAccount'])->orderByDesc('id')
            ->paginate($this->resolvePerPage($request))->withQueryString();

        return view('user.recurring-payments.index', compact('recurring'));
    }

    public function create()
    {
        return view('user.recurring-payments.create', [
            'suppliers' => Supplier::orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'accounts' => Account::where('is_active', true)->whereIn('type', ['expense', 'asset', 'liability'])->orderBy('code')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'supplier_id' => ['nullable', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'payee_name' => ['nullable', 'string', 'max:255', 'required_without:supplier_id'],
            'counter_account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'method' => ['required', Rule::in(RecurringPaymentVoucher::METHODS)],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'frequency' => ['required', Rule::in(RecurringPaymentVoucher::FREQUENCIES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        if (! empty($data['supplier_id'])) {
            $data['payee_name'] = Supplier::find($data['supplier_id'])->name;
        }

        $recurring = RecurringPaymentVoucher::create($data + [
            'created_by' => Auth::id(), 'next_run_date' => $data['start_date'],
        ]);

        AuditLog::record('recurring_payment.create', $recurring, __('Created recurring payment ":title"', ['title' => $recurring->title]));

        return redirect()->route('app.recurring-payments.index')->with('status', __('Recurring payment created. A payment voucher is made on each run date; amounts at or above your approval threshold wait for approval.'));
    }

    public function pause(RecurringPaymentVoucher $recurringPayment): RedirectResponse
    {
        $recurringPayment->update(['status' => 'paused']);

        return back()->with('status', __('Recurring payment paused.'));
    }

    public function resume(RecurringPaymentVoucher $recurringPayment): RedirectResponse
    {
        if ($recurringPayment->end_date && $recurringPayment->next_run_date->gt($recurringPayment->end_date)) {
            return back()->withErrors(['recurring' => __('This schedule has already run to its end date.')]);
        }

        $recurringPayment->update(['status' => 'active']);

        return back()->with('status', __('Recurring payment resumed.'));
    }

    public function destroy(RecurringPaymentVoucher $recurringPayment): RedirectResponse
    {
        AuditLog::record('recurring_payment.delete', null, __('Deleted recurring payment ":title"', ['title' => $recurringPayment->title]));
        $recurringPayment->delete();

        return back()->with('status', __('Recurring payment deleted. Vouchers already created are unaffected.'));
    }
}
