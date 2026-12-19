<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\EnforcesApprovalSeparation;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Services\Accounting\LedgerPostingService;
use App\Services\MpdfRenderer;
use App\Services\Payroll\GosiCalculator;
use App\Services\Payroll\WpsSifExporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PayrollRunController extends Controller
{
    use EnforcesApprovalSeparation, ResolvesPerPage;

    public function index(Request $request)
    {
        $payrollRuns = PayrollRun::orderByDesc('period_year')->orderByDesc('period_month')->paginate($this->resolvePerPage($request))->withQueryString();

        return view('user.payroll.index', compact('payrollRuns'));
    }

    public function create()
    {
        $activeEmployeeCount = Employee::where('status', 'active')->count();

        return view('user.payroll.create', [
            'activeEmployeeCount' => $activeEmployeeCount,
            'nextMonth' => now()->month,
            'nextYear' => now()->year,
        ]);
    }

    /**
     * Snapshots every active employee's current salary into a new draft
     * run — a later salary change must not silently rewrite a run
     * that's already been generated (see payroll_run_items' own
     * docblock in its migration).
     */
    public function store(Request $request, GosiCalculator $gosiCalculator)
    {
        $company = Auth::user()->company;

        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        $data = $request->validate([
            'period_month' => ['required', 'integer', 'min:1', 'max:12'],
            'period_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'pay_date' => ['required', 'date'],
        ]);

        $exists = PayrollRun::where('period_month', $data['period_month'])
            ->where('period_year', $data['period_year'])
            ->whereIn('status', ['draft', 'approved', 'paid'])
            ->exists();

        if ($exists) {
            return back()->withErrors(['period_month' => __('A payroll run already exists for this period.')])->withInput();
        }

        $employees = Employee::where('status', 'active')->get();

        if ($employees->isEmpty()) {
            return back()->withErrors(['period_month' => __('There are no active employees to run payroll for.')])->withInput();
        }

        $payrollRun = DB::transaction(function () use ($company, $data, $employees, $gosiCalculator) {
            $run = PayrollRun::create([
                'run_number' => $company->nextPayrollRunNumber(),
                'period_month' => $data['period_month'],
                'period_year' => $data['period_year'],
                'pay_date' => $data['pay_date'],
                'status' => 'draft',
                'created_by' => Auth::id(),
            ]);

            $attendance = \App\Models\AttendanceEntry::where('period_month', $data['period_month'])
                ->where('period_year', $data['period_year'])->get()->keyBy('employee_id');
            $multiplier = (float) ($company->overtime_multiplier ?: 1.5);

            foreach ($employees as $employee) {
                $gosi = $gosiCalculator->calculate($employee);
                $fullGross = $employee->grossSalary();

                // Unpaid absence is deducted at 1/30 of the full monthly pay
                // per day; overtime is paid at the hourly basic rate
                // (basic / 30 days / 8 hours) times the company multiplier.
                $entry = $attendance->get($employee->id);
                $absenceDays = $entry ? min((float) $entry->absence_days, 30.0) : 0.0;
                $overtimeHours = $entry ? (float) $entry->overtime_hours : 0.0;
                $absenceDeduction = min($fullGross, round($fullGross / 30 * $absenceDays, 2));
                $overtimePay = round((float) $employee->basic_salary / 30 / 8 * $overtimeHours * $multiplier, 2);
                $gross = round($fullGross - $absenceDeduction + $overtimePay, 2);
                // Loan instalments are withheld automatically — capped so a
                // loan deduction can never take net pay below zero.
                $loanDeduction = min(
                    round($employee->activeLoans()->get()->sum(fn (\App\Models\EmployeeLoan $l) => $l->nextDeduction()), 2),
                    max(0.0, round($gross - $gosi['employee_contribution'], 2))
                );
                $net = round($gross - $gosi['employee_contribution'] - $loanDeduction, 2);

                PayrollRunItem::create([
                    'payroll_run_id' => $run->id,
                    'employee_id' => $employee->id,
                    'basic_salary' => $employee->basic_salary,
                    'housing_allowance' => $employee->housing_allowance,
                    'transport_allowance' => $employee->transport_allowance,
                    'other_allowance' => $employee->other_allowance,
                    'gross_salary' => $gross,
                    'gosi_employee_contribution' => $gosi['employee_contribution'],
                    'gosi_employer_contribution' => $gosi['employer_contribution'],
                    'other_deductions' => 0,
                    'loan_deduction' => $loanDeduction,
                    'net_salary' => $net,
                    'days_worked' => max(0, 30 - (int) ceil($absenceDays)),
                    'overtime_hours' => $overtimeHours,
                    'overtime_pay' => $overtimePay,
                    'absence_days' => $absenceDays,
                    'absence_deduction' => $absenceDeduction,
                ]);
            }

            $run->recalculateTotals();

            return $run;
        });

        AuditLog::record('payroll_run.create', $payrollRun, __('Generated payroll run :number for :count employees', ['number' => $payrollRun->run_number, 'count' => $employees->count()]));

        return redirect()->route('app.payroll.show', $payrollRun)->with('status', __('Payroll run generated as a draft. Review it, then approve.'));
    }

    public function show(PayrollRun $payrollRun)
    {
        $payrollRun->load('items.employee', 'creator', 'approver', 'bankAccount');

        return view('user.payroll.show', [
            'payrollRun' => $payrollRun,
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    /**
     * Updates one payslip's deductions/days worked before approval —
     * the only field a draft run's items should still change (salary
     * components themselves are the employee's own snapshot at
     * generation time).
     */
    public function updateItem(Request $request, PayrollRun $payrollRun, PayrollRunItem $item)
    {
        abort_unless($item->payroll_run_id === $payrollRun->id, 404);

        if ($payrollRun->status !== 'draft') {
            return back()->withErrors(['payroll_run' => __('Only a draft run can be edited.')]);
        }

        $data = $request->validate([
            'other_deductions' => ['required', 'numeric', 'min:0'],
            'loan_deduction' => ['nullable', 'numeric', 'min:0'],
            'days_worked' => ['required', 'integer', 'min:0', 'max:31'],
            'bonus_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'bonus_note' => ['nullable', 'string', 'max:160'],
        ]);

        // A one-off earning (bonus, commission, allowance for this month only).
        // It adds to gross pay but is not part of the GOSI wage, so the GOSI
        // figures stay as generated.
        $bonus = round((float) ($data['bonus_amount'] ?? $item->bonus_amount), 2);
        $data['bonus_amount'] = $bonus;
        $data['bonus_note'] = $bonus > 0 ? ($data['bonus_note'] ?? $item->bonus_note) : null;
        $data['gross_salary'] = round((float) $item->gross_salary - (float) $item->bonus_amount + $bonus, 2);

        $data['loan_deduction'] = round((float) ($data['loan_deduction'] ?? $item->loan_deduction), 2);
        $loanCap = round($item->employee->activeLoans()->get()->sum(fn (\App\Models\EmployeeLoan $l) => $l->remaining()), 2);
        if ($data['loan_deduction'] > $loanCap + 0.004) {
            return back()->withErrors(['loan_deduction' => __('The loan deduction cannot exceed what the employee still owes (:left).', ['left' => number_format($loanCap, 2)])]);
        }

        $data['net_salary'] = round($data['gross_salary'] - (float) $item->gosi_employee_contribution - $data['other_deductions'] - $data['loan_deduction'], 2);

        if ($data['net_salary'] < 0) {
            return back()->withErrors(['other_deductions' => __('Deductions cannot exceed gross salary.')]);
        }

        $item->update($data);
        $payrollRun->recalculateTotals();

        return back()->with('status', __('Payslip updated.'));
    }

    public function approve(PayrollRun $payrollRun, LedgerPostingService $ledger)
    {
        // Same senior-approval gate as every other "approve and post"
        // action in the app (BillController, PaymentVoucherController,
        // ReceiptVoucherController, ManualJournalEntryController,
        // ExpenseController, PurchaseOrderController) — approving a
        // payroll run posts a real salaries-payable liability, and
        // nothing stopped any user with ordinary payroll module access
        // from both generating and approving the same run, with no
        // second person required.
        abort_unless(Auth::user()->hasPermission('approvals'), 403);

        if ($payrollRun->status !== 'draft') {
            return back()->withErrors(['payroll_run' => __('Only a draft run can be approved.')]);
        }

        if ($this->approvalBlockedBySelfApproval($payrollRun->created_by, $payrollRun->company_id)) {
            return back()->withErrors(['payroll_run' => __('You generated this payroll run — it must be approved by a different user.')]);
        }

        DB::transaction(function () use ($payrollRun, $ledger) {
            $payrollRun->update([
                'status' => 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            $ledger->postPayrollRun($payrollRun);
            $this->recordLoanRepayments($payrollRun);
        });

        AuditLog::record('payroll_run.approve', $payrollRun, __('Approved payroll run :number', ['number' => $payrollRun->run_number]));

        return back()->with('status', __('Payroll run approved and posted to the ledger.'));
    }

    /**
     * Audit finding PAYROLL-01: this used to just flip the status column
     * — SALARIES_PAYABLE (credited when the run was approved) stayed on
     * the books forever as an outstanding liability, and no bank/cash
     * account was ever relieved for what was actually paid out. Now
     * requires the funding account and posts the settlement — the exact
     * liability-vs-bank pattern every other "pay this off" action in the
     * app (BillPayment, InvoicePayment, PaymentVoucher) already follows.
     */
    public function markPaid(Request $request, PayrollRun $payrollRun, LedgerPostingService $ledger)
    {
        // Same gate as approve() above — this is the step that actually
        // releases real cash out of the bank account, so it gets the
        // same senior sign-off requirement.
        abort_unless(Auth::user()->hasPermission('approvals'), 403);

        if ($payrollRun->status !== 'approved') {
            return back()->withErrors(['payroll_run' => __('Only an approved run can be marked as paid.')]);
        }

        $data = $request->validate([
            'bank_account_id' => ['required', Rule::exists('bank_accounts', 'id')->where('company_id', Auth::user()->company_id)->where('is_active', true)],
        ]);

        DB::transaction(function () use ($payrollRun, $data, $ledger) {
            $payrollRun->update(['status' => 'paid', 'paid_at' => now(), 'bank_account_id' => $data['bank_account_id']]);

            $ledger->postPayrollRunSettlement($payrollRun, BankAccount::findOrFail($data['bank_account_id']));
        });

        AuditLog::record('payroll_run.paid', $payrollRun, __('Marked payroll run :number as paid', ['number' => $payrollRun->run_number]));

        return back()->with('status', __('Payroll run marked as paid.'));
    }

    public function cancel(PayrollRun $payrollRun, LedgerPostingService $ledger)
    {
        if (! in_array($payrollRun->status, ['draft', 'approved'], true)) {
            return back()->withErrors(['payroll_run' => __('A paid run cannot be cancelled.')]);
        }

        DB::transaction(function () use ($payrollRun, $ledger) {
            if ($payrollRun->status === 'approved') {
                $ledger->reverse($payrollRun->company, 'payroll_run', $payrollRun->id, __('Payroll run :number cancelled', ['number' => $payrollRun->run_number]));
            }

            $payrollRun->update(['status' => 'cancelled']);
            $this->undoLoanRepayments($payrollRun);
        });

        AuditLog::record('payroll_run.cancel', $payrollRun, __('Cancelled payroll run :number', ['number' => $payrollRun->run_number]));

        return redirect()->route('app.payroll.index')->with('status', __('Payroll run cancelled.'));
    }

    public function downloadWps(PayrollRun $payrollRun, WpsSifExporter $exporter)
    {
        try {
            $sif = $exporter->export($payrollRun->company, $payrollRun);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['wps' => $e->getMessage()]);
        }

        return response($sif, 200, [
            'Content-Type' => 'text/plain',
            'Content-Disposition' => 'attachment; filename="WPS-'.$payrollRun->run_number.'.sif"',
        ]);
    }

    public function payslipPdf(PayrollRun $payrollRun, PayrollRunItem $item, MpdfRenderer $renderer)
    {
        abort_unless($item->payroll_run_id === $payrollRun->id, 404);

        $item->loadMissing('employee');

        $pdf = $renderer->render('user.payroll.payslip-pdf', [
            'payrollRun' => $payrollRun,
            'item' => $item,
            'company' => $payrollRun->company,
        ]);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="Payslip-'.$item->employee->employee_number.'-'.$payrollRun->run_number.'.pdf"',
        ]);
    }

    /** Email one employee their payslip (payroll run must be past draft). */
    public function emailPayslip(PayrollRun $payrollRun, PayrollRunItem $item, MpdfRenderer $renderer, \App\Services\CompanyMailService $mailService)
    {
        abort_unless($item->payroll_run_id === $payrollRun->id, 404);

        if ($payrollRun->status === 'draft') {
            return back()->withErrors(['payslip' => __('Approve the payroll run before emailing payslips.')]);
        }

        $item->loadMissing('employee');
        if (! $item->employee->email) {
            return back()->withErrors(['payslip' => __(':name has no email address on file.', ['name' => $item->employee->full_name])]);
        }

        $this->sendPayslip($payrollRun, $item, $renderer, $mailService);

        return back()->with('status', __('Payslip emailed to :email.', ['email' => $item->employee->email]));
    }

    /** Email every employee on the run their payslip; reports who was skipped for lack of an email. */
    public function emailAllPayslips(PayrollRun $payrollRun, MpdfRenderer $renderer, \App\Services\CompanyMailService $mailService)
    {
        if ($payrollRun->status === 'draft') {
            return back()->withErrors(['payslip' => __('Approve the payroll run before emailing payslips.')]);
        }

        $sent = 0;
        $skipped = [];
        foreach ($payrollRun->items()->with('employee')->get() as $item) {
            if (! $item->employee?->email) {
                $skipped[] = $item->employee?->full_name ?? '#'.$item->id;

                continue;
            }
            $this->sendPayslip($payrollRun, $item, $renderer, $mailService);
            $sent++;
        }

        $message = __(':count payslip(s) emailed.', ['count' => $sent]);
        if ($skipped) {
            $message .= ' '.__('Skipped (no email on file): :names.', ['names' => implode(', ', $skipped)]);
        }

        return back()->with('status', $message);
    }

    private function sendPayslip(PayrollRun $payrollRun, PayrollRunItem $item, MpdfRenderer $renderer, \App\Services\CompanyMailService $mailService): void
    {
        $company = $payrollRun->company;
        $pdf = $renderer->render('user.payroll.payslip-pdf', ['payrollRun' => $payrollRun, 'item' => $item, 'company' => $company]);

        $mailService->applyFor($company);
        \Illuminate\Support\Facades\Mail::to($item->employee->email)->send(new \App\Mail\PayslipMail($item->employee, $payrollRun, $company, $pdf));
    }

    /** Spread each employee's withheld loan deduction over their active loans, oldest first. */
    private function recordLoanRepayments(PayrollRun $payrollRun): void
    {
        foreach ($payrollRun->items()->where('loan_deduction', '>', 0)->get() as $item) {
            $left = (float) $item->loan_deduction;

            foreach ($item->employee->activeLoans()->orderBy('issued_on')->orderBy('id')->get() as $loan) {
                if ($left <= 0.004) {
                    break;
                }
                $take = round(min($left, $loan->remaining()), 2);
                if ($take <= 0) {
                    continue;
                }
                $loan->repayments()->create(['payroll_run_id' => $payrollRun->id, 'amount' => $take, 'repaid_on' => $payrollRun->pay_date]);
                $left = round($left - $take, 2);

                if ($loan->remaining() <= 0.004) {
                    $loan->update(['status' => 'settled']);
                }
            }
        }
    }

    /** A cancelled run takes back its repayments, reopening any loan it had settled. */
    private function undoLoanRepayments(PayrollRun $payrollRun): void
    {
        $loanIds = \App\Models\EmployeeLoanRepayment::where('payroll_run_id', $payrollRun->id)->pluck('employee_loan_id')->unique();
        \App\Models\EmployeeLoanRepayment::where('payroll_run_id', $payrollRun->id)->delete();

        \App\Models\EmployeeLoan::withoutGlobalScopes()->whereIn('id', $loanIds)->where('status', 'settled')->get()
            ->each(fn (\App\Models\EmployeeLoan $loan) => $loan->remaining() > 0.004 ? $loan->update(['status' => 'active']) : null);
    }
}
