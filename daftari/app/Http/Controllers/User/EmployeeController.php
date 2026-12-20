<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\CostCenter;
use App\Models\Employee;
use App\Models\EndOfServiceSettlement;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Payroll\EndOfServiceCalculator;
use App\Services\Payroll\LeaveRequestService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmployeeController extends Controller
{
    use ResolvesPerPage;

    /**
     * "no end-of-service provision" (external accounts review, EX-14/
     * CJE-08) — the app only ever computed end-of-service gratuity
     * (EndOfServiceCalculator, Labor Law Art. 84-87) the moment an
     * employee was actually terminated, so there was no way to get a
     * year-end accrual figure for a still-employed staff member without
     * ending their employment just to see a number. This read-only
     * preview reuses that exact same calculation, assuming full
     * entitlement (the standard accrual basis — a provision books what
     * would be owed if employment ended today, not a resignation-
     * discounted figure, since no one knows in advance how it will end)
     * as of a chosen date instead of an actual termination date. Nothing
     * is posted or changed by viewing this.
     */
    public function endOfServiceEstimate(Request $request)
    {
        $asOf = $request->filled('as_of') ? Carbon::parse($request->query('as_of'))->endOfDay() : now()->endOfDay();
        $calculator = new EndOfServiceCalculator;

        $employees = Employee::where('status', 'active')->orderBy('full_name')->get()->map(function (Employee $employee) use ($calculator, $asOf) {
            $result = $calculator->calculate(
                (float) $employee->basic_salary,
                $employee->hire_date,
                $asOf,
                EndOfServiceCalculator::REASON_TERMINATION,
            );

            return (object) [
                'employee' => $employee,
                'years_of_service' => $result['years_of_service'],
                'gratuity_days' => $result['gratuity_days'],
                'gratuity_amount' => $result['gratuity_amount'],
            ];
        });

        return view('user.employees.end-of-service-estimate', [
            'asOf' => $asOf,
            'rows' => $employees,
            'total' => $employees->sum('gratuity_amount'),
        ]);
    }

    public function index(Request $request)
    {
        $query = Employee::with('branch')->orderBy('full_name');

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

                \App\Support\ListSearch::apply($query, $request->query('search'), ['full_name','employee_number','email','job_title','notes']);

$employees = $query->paginate($this->resolvePerPage($request))->withQueryString();

        return view('user.employees.index', compact('employees'));
    }

    public function create()
    {
        return view('user.employees.form', [
            'employee' => new Employee,
            'branches' => Branch::orderBy('name')->get(),
            'costCenters' => CostCenter::where('is_active', true)->orderBy('code')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $company = Auth::user()->company;

        // Guarantees the payroll system accounts (and their mappings)
        // exist even for a company created before this feature shipped —
        // new companies already get them for free via
        // Account::seedSystemAccounts() at signup.
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        $data = $this->validated($request);
        $data['employee_number'] = $company->nextEmployeeNumber();

        $employee = Employee::create($data);

        AuditLog::record('employee.create', $employee, __('Added employee :name', ['name' => $employee->full_name]));

        return redirect()->route('app.employees.index')->with('status', __('Employee added.'));
    }

    public function edit(Employee $employee)
    {
        return view('user.employees.form', [
            'employee' => $employee,
            'branches' => Branch::orderBy('name')->get(),
            'costCenters' => CostCenter::where('is_active', true)->orderBy('code')->get(),
        ]);
    }

    public function update(Request $request, Employee $employee)
    {
        $employee->update($this->validated($request, $employee));

        AuditLog::record('employee.update', $employee, __('Updated employee :name', ['name' => $employee->full_name]));

        return redirect()->route('app.employees.index')->with('status', __('Employee updated.'));
    }

    public function destroy(Employee $employee)
    {
        if ($employee->payrollRunItems()->exists()) {
            return back()->withErrors(['employee' => __('This employee has payroll history and cannot be deleted. Mark them terminated instead.')]);
        }

        $name = $employee->full_name;
        $employee->delete();

        AuditLog::record('employee.delete', null, __('Deleted employee :name', ['name' => $name]));

        return redirect()->route('app.employees.index')->with('status', __('Employee deleted.'));
    }

    /**
     * Terminating an employee also calculates their end-of-service
     * gratuity right away — HR needs that figure to plan the final
     * settlement, and it's the natural moment to record it (see
     * EndOfServiceCalculator for the Saudi Labor Law basis).
     */
    public function terminate(Request $request, Employee $employee, LedgerPostingService $ledger)
    {
        $data = $request->validate([
            'termination_date' => ['required', 'date', 'after_or_equal:'.$employee->hire_date->toDateString()],
            'reason' => ['required', 'in:resignation,termination,end_of_contract,retirement,death,disability'],
            'pay_unused_leave' => ['nullable', 'boolean'],
            'leave_days' => ['nullable', 'numeric', 'min:0', 'max:365'],
        ]);

        // Audit finding GL-03: the status change, settlement record, and
        // ledger posting used to be three separate, unwrapped writes — a
        // ledger-posting failure (a missing account mapping, a period
        // lock) left the employee permanently marked terminated with a
        // settlement record on file but no corresponding journal entry.
        // One transaction means a failure anywhere in this sequence
        // rolls back the whole termination, not just part of it.
        $settlement = DB::transaction(function () use ($employee, $data, $ledger, $request) {
            $employee->update([
                'status' => 'terminated',
                'termination_date' => $data['termination_date'],
            ]);

            $calculator = new EndOfServiceCalculator;
            $result = $calculator->calculate(
                (float) $employee->basic_salary,
                $employee->hire_date,
                \Illuminate\Support\Carbon::parse($data['termination_date']),
                $data['reason']
            );

            // Unused annual leave is paid out at the last basic salary / 30 per day
            // (Labor Law Art. 111), on by default. HR can enter the days by hand.
            $leaveDays = 0.0;

            if ($request->boolean('pay_unused_leave', true)) {
                $leaveDays = $request->filled('leave_days')
                    ? (float) $data['leave_days']
                    : max(0.0, (float) app(LeaveRequestService::class)->balance($employee, \Illuminate\Support\Carbon::parse($data['termination_date']))['balance']);
            }

            $settlement = EndOfServiceSettlement::create([
                'employee_id' => $employee->id,
                'hire_date' => $employee->hire_date,
                'termination_date' => $data['termination_date'],
                'reason' => $data['reason'],
                'years_of_service' => $result['years_of_service'],
                'last_basic_salary' => $employee->basic_salary,
                'gratuity_days' => $result['gratuity_days'],
                'gratuity_amount' => $result['gratuity_amount'],
                'entitlement_fraction' => $result['entitlement_fraction'],
                'leave_days' => round($leaveDays, 2),
                'leave_amount' => round($leaveDays * ((float) $employee->basic_salary / 30), 2),
                'created_by' => Auth::id(),
            ]);

            if ($settlement->gratuity_amount > 0 || $settlement->leave_amount > 0) {
                $ledger->postEndOfServiceSettlement($settlement);
            }

            return $settlement;
        });

        AuditLog::record('employee.terminate', $employee, __('Terminated employee :name, gratuity :amount, unused leave :leave', ['name' => $employee->full_name, 'amount' => number_format($settlement->gratuity_amount, 2), 'leave' => number_format($settlement->leave_amount, 2)]));

        return redirect()->route('app.employees.index')->with('status', __('Employee terminated. End-of-service settlement calculated.'));
    }

    private function validated(Request $request, ?Employee $employee = null): array
    {
        // Security audit finding D-8: this used a bare, unscoped
        // 'exists:branches,id' — every other controller in the codebase
        // scopes this kind of foreign key to the current company via
        // Rule::exists(...)->where('company_id', ...). Without it, a
        // sequential branch ID belonging to another company would pass
        // validation and get linked to this employee.
        $data = $request->validate([
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', Auth::user()->company_id)],
            'full_name' => ['required', 'string', 'max:255'],
            'full_name_ar' => ['nullable', 'string', 'max:255'],
            'national_id' => ['nullable', 'string', 'max:20'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'date_of_birth' => ['nullable', 'date'],
            'gender' => ['nullable', 'in:male,female'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'cost_center_id' => ['nullable', Rule::exists('cost_centers', 'id')->where('company_id', Auth::user()->company_id)],
            'employment_type' => ['nullable', Rule::in(['full_time', 'contract'])],
            'license_number' => ['nullable', 'string', 'max:30'],
            'license_expiry_date' => ['nullable', 'date'],
            'iqama_expiry_date' => ['nullable', 'date'],
            'passport_number' => ['nullable', 'string', 'max:30'],
            'passport_expiry_date' => ['nullable', 'date'],
            'work_permit_expiry_date' => ['nullable', 'date'],
            'health_card_expiry_date' => ['nullable', 'date'],
            'contract_end_date' => ['nullable', 'date'],
            'hire_date' => ['required', 'date'],
            'iban' => ['nullable', 'string', 'max:34'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'gosi_subscription_number' => ['nullable', 'string', 'max:20'],
            'basic_salary' => ['required', 'numeric', 'min:0'],
            'housing_allowance' => ['nullable', 'numeric', 'min:0'],
            'transport_allowance' => ['nullable', 'numeric', 'min:0'],
            'other_allowance' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $data['is_saudi'] = $request->boolean('is_saudi', true);
        $data['is_operator'] = $request->boolean('is_operator');
        $data['employment_type'] = $data['employment_type'] ?? $employee?->employment_type ?? 'full_time';

        // "Column 'transport_allowance' cannot be null" — these three are
        // validated 'nullable' (an employee legitimately has no housing/
        // transport/other allowance), but Laravel's global
        // ConvertEmptyStringsToNull middleware turns a left-blank form
        // field into a real null, not a missing key — so a blank field
        // was reaching Employee::create()/update() as an explicit NULL,
        // which the employees table's own default(0) only covers when the
        // column is omitted from the insert entirely, not when it's
        // present with a NULL value. Zero is exactly what "no allowance"
        // means here, so default to it instead of letting null through.
        foreach (['housing_allowance', 'transport_allowance', 'other_allowance'] as $allowance) {
            $data[$allowance] = $data[$allowance] ?? 0;
        }

        return $data;
    }
}
