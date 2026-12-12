<?php

namespace App\Http\Controllers\User;

use App\Exceptions\PeriodLockedException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * A salary loan/advance repaid by instalments withheld through payroll. The
 * cash handed over sits on "Due from employees"; each approved payroll run
 * takes one instalment (see PayrollRunController) and credits that same
 * account back down.
 */
class EmployeeLoanController extends Controller
{
    public function index()
    {
        return view('user.employee-loans.index', [
            'loans' => EmployeeLoan::with('employee')->withCount('repayments')->latest('issued_on')->latest('id')->get(),
            'employees' => Employee::where('status', 'active')->orderBy('full_name')->get(),
            'accounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, LedgerPostingService $ledger)
    {
        $companyId = Auth::user()->company_id;
        $data = $request->validate([
            'employee_id' => ['required', Rule::exists('employees', 'id')->where('company_id', $companyId)],
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'principal' => ['required', 'numeric', 'min:1', 'max:99999999'],
            'instalment' => ['required', 'numeric', 'min:0.01', 'lte:principal'],
            'issued_on' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $company = Auth::user()->company;
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $employee = Employee::findOrFail($data['employee_id']);

        // A loan the monthly instalment cannot touch (more than the net pay)
        // would silently never be repaid.
        if ((float) $data['instalment'] >= (float) $employee->grossSalary()) {
            return back()->withErrors(['instalment' => __('The instalment must be less than the employee\'s gross monthly salary (:gross).', ['gross' => number_format((float) $employee->grossSalary(), 2)])])->withInput();
        }

        try {
            $loan = DB::transaction(function () use ($data, $company, $ledger) {
                $loan = EmployeeLoan::create($data + ['loan_number' => EmployeeLoan::nextNumber($company->id), 'created_by' => Auth::id(), 'status' => 'active']);

                $advances = AccountMapping::resolve($company->id, 'EMPLOYEE_ADVANCES');
                $cash = BankAccount::findOrFail($data['bank_account_id'])->glAccount();
                if (! $advances || ! $cash) {
                    throw new InvalidArgumentException(__('The Due from Employees mapping or the cash/bank ledger account is missing.'));
                }

                $ledger->post($company, 'employee_loan', $loan->id, __('Employee loan :n', ['n' => $loan->loan_number]), $loan->issued_on, [
                    ['account_id' => $advances->id, 'debit' => (float) $loan->principal],
                    ['account_id' => $cash->id, 'credit' => (float) $loan->principal],
                ]);

                return $loan;
            });
        } catch (PeriodLockedException|InvalidArgumentException $e) {
            return back()->withErrors(['loan' => $e->getMessage()])->withInput();
        }

        AuditLog::record('employee_loan.create', $loan, __('Issued loan :n of :amount to :name', ['n' => $loan->loan_number, 'amount' => number_format((float) $loan->principal, 2), 'name' => $employee->full_name]));

        return back()->with('status', __('Loan :n issued. Instalments are withheld automatically on each payroll run.', ['n' => $loan->loan_number]));
    }

    public function cancel(EmployeeLoan $employeeLoan, LedgerPostingService $ledger)
    {
        if ($employeeLoan->status !== 'active' || $employeeLoan->repayments()->exists()) {
            return back()->withErrors(['loan' => __('Only a loan with no repayments yet can be cancelled.')]);
        }

        try {
            DB::transaction(function () use ($employeeLoan, $ledger) {
                $ledger->reverse($employeeLoan->company, 'employee_loan', $employeeLoan->id, __('Employee loan :n cancelled', ['n' => $employeeLoan->loan_number]));
                $employeeLoan->update(['status' => 'cancelled']);
            });
        } catch (PeriodLockedException|InvalidArgumentException $e) {
            return back()->withErrors(['loan' => $e->getMessage()]);
        }

        AuditLog::record('employee_loan.cancel', $employeeLoan, __('Cancelled loan :n', ['n' => $employeeLoan->loan_number]));

        return back()->with('status', __('Loan cancelled and reversed.'));
    }
}
