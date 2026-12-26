<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Project;
use App\Models\RecurringExpense;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class RecurringExpenseController extends Controller
{
    use ResolvesPerPage;

    public function index(Request $request)
    {
        $recurringExpenses = RecurringExpense::with('category')
            ->orderByDesc('id')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();

        return view('user.recurring-expenses.index', compact('recurringExpenses'));
    }

    /**
     * "Add Duplicate/Copy for Invoices, Quotations, Manual Journal
     * Entries" (and later Recurring Journal Entries) never covered
     * Recurring Expenses — same near-identical-copy need ("same rent
     * schedule, different property"). Mirrors the same ?duplicate_of=
     * handling: prefills onto a brand-new, still-unsaved form, never
     * auto-saved.
     */
    public function create(Request $request)
    {
        $recurringExpense = new RecurringExpense(['start_date' => now()->toDateString(), 'tax_category' => 'standard_15']);

        if ($request->filled('duplicate_of')) {
            $source = RecurringExpense::where('company_id', Auth::user()->company_id)
                ->where('id', $request->integer('duplicate_of'))
                ->first();

            if ($source) {
                $recurringExpense->title = $source->title;
                $recurringExpense->expense_category_id = $source->expense_category_id;
                $recurringExpense->project_id = $source->project_id;
                $recurringExpense->cost_center_id = $source->cost_center_id;
                $recurringExpense->bank_account_id = $source->bank_account_id;
                $recurringExpense->account_id = $source->account_id;
                $recurringExpense->vendor_name = $source->vendor_name;
                $recurringExpense->description = $source->description;
                $recurringExpense->gross_amount = $source->gross_amount;
                $recurringExpense->tax_category = $source->tax_category;
                $recurringExpense->reference = $source->reference;
                $recurringExpense->frequency = $source->frequency;
                $recurringExpense->notes = $source->notes;
            }
        }

        return view('user.recurring-expenses.form', [
            'recurringExpense' => $recurringExpense,
            'categories' => ExpenseCategory::orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'glAccounts' => Account::where('is_active', true)->orderBy('code')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['created_by'] = Auth::id();
        $data['next_run_date'] = $data['start_date'];

        $recurringExpense = RecurringExpense::create($data);

        AuditLog::record('recurring_expense.create', $recurringExpense, __('Created recurring expense ":title"', ['title' => $recurringExpense->title]));

        return redirect()->route('app.recurring-expenses.index')->with('status', __('Recurring expense created.'));
    }

    public function edit(RecurringExpense $recurringExpense)
    {
        return view('user.recurring-expenses.form', [
            'recurringExpense' => $recurringExpense,
            'categories' => ExpenseCategory::orderBy('name')->get(),
            'projects' => Project::orderBy('name')->get(),
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
            'glAccounts' => Account::where('is_active', true)->orderBy('code')->get(),
        ]);
    }

    public function update(Request $request, RecurringExpense $recurringExpense)
    {
        $data = $this->validated($request);
        unset($data['start_date']);

        $recurringExpense->update($data);

        AuditLog::record('recurring_expense.update', $recurringExpense, __('Updated recurring expense ":title"', ['title' => $recurringExpense->title]));

        return redirect()->route('app.recurring-expenses.index')->with('status', __('Recurring expense updated.'));
    }

    public function pause(RecurringExpense $recurringExpense)
    {
        $recurringExpense->update(['status' => 'paused']);

        AuditLog::record('recurring_expense.pause', $recurringExpense, __('Paused recurring expense ":title"', ['title' => $recurringExpense->title]));

        return back()->with('status', __('Recurring expense paused.'));
    }

    public function resume(RecurringExpense $recurringExpense)
    {
        // Same guard as RecurringJournalEntryController::resume() — see its
        // comment for why: resuming past end_date used to blindly bump
        // next_run_date to today regardless, generating a real expense
        // dated after the user explicitly told the schedule to stop.
        if ($recurringExpense->end_date && $recurringExpense->end_date->isPast()) {
            return back()->withErrors(['recurring_expense' => __('This recurrence\'s end date (:date) has already passed — edit it to a later date before resuming.', ['date' => $recurringExpense->end_date->format('Y-m-d')])]);
        }

        $recurringExpense->update([
            'status' => 'active',
            'next_run_date' => $recurringExpense->next_run_date->isPast() ? now()->toDateString() : $recurringExpense->next_run_date,
        ]);

        AuditLog::record('recurring_expense.resume', $recurringExpense, __('Resumed recurring expense ":title"', ['title' => $recurringExpense->title]));

        return back()->with('status', __('Recurring expense resumed.'));
    }

    public function destroy(RecurringExpense $recurringExpense)
    {
        $title = $recurringExpense->title;
        $recurringExpense->delete();

        AuditLog::record('recurring_expense.delete', null, __('Deleted recurring expense ":title"', ['title' => $title]));

        return redirect()->route('app.recurring-expenses.index')->with('status', __('Recurring expense deleted.'));
    }

    private function validated(Request $request): array
    {
        $companyId = Auth::user()->company_id;

        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'expense_category_id' => ['nullable', Rule::exists('expense_categories', 'id')->where('company_id', $companyId)],
            'project_id' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $companyId)],
            'cost_center_id' => \App\Support\CostCentreChoice::rule($companyId),
            'bank_account_id' => ['nullable', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'vendor_name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'gross_amount' => ['required', 'numeric', 'min:0.01'],
            'tax_category' => ['required', Rule::in(Expense::TAX_CATEGORIES)],
            'reference' => ['nullable', 'string', 'max:255'],
            'frequency' => ['required', Rule::in(RecurringExpense::FREQUENCIES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after:start_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
