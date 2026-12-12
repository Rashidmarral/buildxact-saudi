<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\AuditLog;
use App\Models\RecurringBill;
use App\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class RecurringBillController extends Controller
{
    use ResolvesPerPage;

    public function index(Request $request)
    {
        $recurringBills = RecurringBill::with('supplier')->orderByDesc('id')->paginate($this->resolvePerPage($request))->withQueryString();

        return view('user.recurring-bills.index', compact('recurringBills'));
    }

    public function create()
    {
        return view('user.recurring-bills.create', [
            'suppliers' => Supplier::orderBy('name')->get(),
            'accounts' => Auth::user()->company->accounts()->where('is_active', true)->whereIn('type', ['expense', 'asset'])->orderBy('code')->get(),
            'defaultVat' => \App\Models\TaxRate::defaultRate(Auth::user()->company_id),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'title' => ['required', 'string', 'max:255'],
            'frequency' => ['required', Rule::in(RecurringBill::FREQUENCIES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'due_days' => ['required', 'integer', 'min:0', 'max:365'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
        ]);

        $recurring = RecurringBill::create([
            'supplier_id' => $data['supplier_id'], 'created_by' => Auth::id(), 'title' => $data['title'],
            'frequency' => $data['frequency'], 'start_date' => $data['start_date'], 'next_run_date' => $data['start_date'],
            'end_date' => $data['end_date'] ?? null, 'due_days' => $data['due_days'],
            'items' => array_values($data['items']),
        ]);

        AuditLog::record('recurring_bill.create', $recurring, __('Created recurring bill ":title"', ['title' => $recurring->title]));

        return redirect()->route('app.recurring-bills.index')->with('status', __('Recurring bill created. A draft bill is made on each run date for you to review.'));
    }

    public function pause(RecurringBill $recurringBill): RedirectResponse
    {
        $recurringBill->update(['status' => 'paused']);

        return back()->with('status', __('Recurring bill paused.'));
    }

    public function resume(RecurringBill $recurringBill): RedirectResponse
    {
        if ($recurringBill->end_date && $recurringBill->next_run_date->gt($recurringBill->end_date)) {
            return back()->withErrors(['recurring' => __('This schedule has already run to its end date.')]);
        }

        $recurringBill->update(['status' => 'active']);

        return back()->with('status', __('Recurring bill resumed.'));
    }

    public function destroy(RecurringBill $recurringBill): RedirectResponse
    {
        AuditLog::record('recurring_bill.delete', null, __('Deleted recurring bill ":title"', ['title' => $recurringBill->title]));
        $recurringBill->delete();

        return back()->with('status', __('Recurring bill deleted. Bills already created are unaffected.'));
    }
}
