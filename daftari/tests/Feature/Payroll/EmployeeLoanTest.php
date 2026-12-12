<?php

namespace Tests\Feature\Payroll;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeLoanTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true, 'has_payroll' => true]);
        $company = Company::create(['name' => 'Loan Co.', 'slug' => 'loan-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Subscription::create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 50000, 'is_active' => true]);
        $employee = Employee::create(['company_id' => $company->id, 'employee_number' => $company->nextEmployeeNumber(), 'full_name' => 'Ahmed Ali', 'is_saudi' => true, 'hire_date' => now()->subYears(2), 'status' => 'active', 'basic_salary' => 8000, 'housing_allowance' => 2000]);

        return [$company, $owner, $bank, $employee];
    }

    private function issue(User $owner, $bank, $employee, float $principal = 3000, float $instalment = 1000): void
    {
        $this->actingAs($owner)->post(route('app.employee-loans.store'), [
            'employee_id' => $employee->id, 'bank_account_id' => $bank->id, 'principal' => $principal, 'instalment' => $instalment, 'issued_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
    }

    private function runPayroll(User $owner, int $monthOffset = 0): PayrollRun
    {
        $date = now()->addMonths($monthOffset);
        $this->actingAs($owner)->post(route('app.payroll.store'), ['period_month' => $date->month, 'period_year' => $date->year, 'pay_date' => $date->toDateString()])->assertSessionHasNoErrors();

        return PayrollRun::latest('id')->first();
    }

    public function test_issuing_a_loan_posts_due_from_employees_against_cash(): void
    {
        [$company, $owner, $bank, $employee] = $this->setUpAll();
        $this->issue($owner, $bank, $employee);

        $loan = EmployeeLoan::firstOrFail();
        $this->assertSame('LN-0001', $loan->loan_number);
        $entry = JournalEntry::where('source_type', 'employee_loan')->firstOrFail();
        $this->assertSame(AccountMapping::resolve($company->id, 'EMPLOYEE_ADVANCES')->id, $entry->lines->firstWhere('debit', '>', 0)->account_id);
        $this->assertSame(3000.0, $entry->totalDebit());
        $this->get(route('app.employee-loans.index'))->assertOk()->assertSee('LN-0001');
    }

    public function test_payroll_withholds_the_instalment_and_repays_the_loan_when_approved(): void
    {
        [$company, $owner, $bank, $employee] = $this->setUpAll();
        $this->issue($owner, $bank, $employee);

        $run = $this->runPayroll($owner);
        $item = $run->items()->firstOrFail();
        $this->assertSame('1000.00', (string) $item->loan_deduction);
        $this->assertSame(round((float) $item->gross_salary - (float) $item->gosi_employee_contribution - 1000, 2), (float) $item->net_salary);
        $this->assertSame(0.0, EmployeeLoan::first()->repaid());

        $this->post(route('app.payroll.approve', $run))->assertSessionHasNoErrors();
        $loan = EmployeeLoan::first();
        $this->assertSame(1000.0, $loan->repaid());
        $this->assertSame(2000.0, $loan->remaining());
        $this->assertSame('active', $loan->status);

        $entry = JournalEntry::where('source_type', 'payroll_run')->firstOrFail();
        $advances = AccountMapping::resolve($company->id, 'EMPLOYEE_ADVANCES');
        $this->assertSame(1000.0, (float) $entry->lines->where('account_id', $advances->id)->sum('credit'));
        $this->assertSame(round($entry->totalDebit(), 2), round($entry->totalCredit(), 2));
    }

    public function test_loan_settles_after_the_last_instalment_and_final_one_is_capped(): void
    {
        [$company, $owner, $bank, $employee] = $this->setUpAll();
        $this->issue($owner, $bank, $employee, 1500, 1000);

        $this->post(route('app.payroll.approve', $this->runPayroll($owner)));
        $second = $this->runPayroll($owner, 1);
        $this->assertSame('500.00', (string) $second->items()->first()->loan_deduction);
        $this->post(route('app.payroll.approve', $second));

        $loan = EmployeeLoan::first();
        $this->assertSame('settled', $loan->status);
        $this->assertSame(0.0, $loan->remaining());

        $third = $this->runPayroll($owner, 2);
        $this->assertSame('0.00', (string) $third->items()->first()->loan_deduction);
    }

    public function test_cancelling_an_approved_run_restores_the_balance(): void
    {
        [$company, $owner, $bank, $employee] = $this->setUpAll();
        $this->issue($owner, $bank, $employee, 1000, 1000);
        $run = $this->runPayroll($owner);
        $this->post(route('app.payroll.approve', $run));
        $this->assertSame('settled', EmployeeLoan::first()->status);

        $this->post(route('app.payroll.cancel', $run->fresh()))->assertSessionHasNoErrors();
        $loan = EmployeeLoan::first();
        $this->assertSame('active', $loan->status);
        $this->assertSame(1000.0, $loan->remaining());
    }

    public function test_loan_cannot_be_cancelled_after_a_repayment_but_can_before(): void
    {
        [$company, $owner, $bank, $employee] = $this->setUpAll();
        $this->issue($owner, $bank, $employee);
        $loan = EmployeeLoan::first();

        $this->post(route('app.employee-loans.cancel', $loan))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $loan->fresh()->status);

        $this->issue($owner, $bank, $employee);
        $second = EmployeeLoan::where('status', 'active')->first();
        $this->post(route('app.payroll.approve', $this->runPayroll($owner)));
        $this->post(route('app.employee-loans.cancel', $second))->assertSessionHasErrors('loan');
    }

    public function test_instalment_must_be_below_gross_salary(): void
    {
        [$company, $owner, $bank, $employee] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.employee-loans.store'), [
            'employee_id' => $employee->id, 'bank_account_id' => $bank->id, 'principal' => 50000, 'instalment' => 12000, 'issued_on' => now()->toDateString(),
        ])->assertSessionHasErrors('instalment');
        $this->assertSame(0, EmployeeLoan::count());
    }
}
