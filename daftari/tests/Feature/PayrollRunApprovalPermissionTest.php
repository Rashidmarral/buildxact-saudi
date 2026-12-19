<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PayrollRunController::approve() posts a real salaries-payable GL entry
 * and markPaid() posts a real bank settlement, yet neither checked the
 * "approvals" permission the way every other "approve and post" action
 * in the app now does (Bill, PaymentVoucher, ReceiptVoucher,
 * ManualJournalEntry, Expense, Quotation, PurchaseOrder) — any user with
 * ordinary payroll module access, the same permission needed just to
 * generate a run, could single-handedly approve and pay it with no
 * senior sign-off and no second person required.
 */
class PayrollRunApprovalPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Payroll Permission Co.', 'slug' => 'payroll-permission-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeNonApprover(Company $company): User
    {
        $role = Role::create(['company_id' => $company->id, 'name' => 'Payroll Clerk', 'slug' => 'payroll-clerk-'.uniqid(), 'permissions' => ['payroll']]);
        $member = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $member->roles()->attach($role->id);

        return $member;
    }

    private function makeApprover(Company $company): User
    {
        $role = Role::create(['company_id' => $company->id, 'name' => 'Payroll Approver', 'slug' => 'payroll-approver-'.uniqid(), 'permissions' => ['payroll', 'approvals']]);
        $member = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $member->roles()->attach($role->id);

        return $member;
    }

    private function makeDraftRun(Company $company, User $owner): PayrollRun
    {
        Employee::create([
            'company_id' => $company->id, 'employee_number' => 'EMP-1', 'full_name' => 'Test Employee',
            'is_saudi' => true, 'hire_date' => now()->subYear()->toDateString(), 'status' => 'active',
            'basic_salary' => 5000, 'housing_allowance' => 1000, 'transport_allowance' => 0, 'other_allowance' => 0,
        ]);

        $this->actingAs($owner)->post(route('app.payroll.store'), [
            'period_month' => now()->month, 'period_year' => now()->year, 'pay_date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();

        return PayrollRun::latest('id')->first();
    }

    public function test_a_user_without_approvals_permission_cannot_approve_a_draft_payroll_run(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $run = $this->makeDraftRun($company, $owner);
        $staff = $this->makeNonApprover($company);

        $this->actingAs($staff)->post(route('app.payroll.approve', $run))->assertForbidden();
        $this->assertSame('draft', $run->fresh()->status);
    }

    public function test_a_user_with_approvals_permission_can_approve_a_draft_payroll_run(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $run = $this->makeDraftRun($company, $owner);
        $approver = $this->makeApprover($company);

        $this->actingAs($approver)->post(route('app.payroll.approve', $run))->assertSessionDoesntHaveErrors();

        $this->assertSame('approved', $run->fresh()->status);
    }

    public function test_a_user_without_approvals_permission_cannot_mark_an_approved_run_as_paid(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $run = $this->makeDraftRun($company, $owner);
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'is_active' => true]);
        $run->update(['status' => 'approved', 'approved_by' => $owner->id, 'approved_at' => now()]);

        $staff = $this->makeNonApprover($company);

        $this->actingAs($staff)->post(route('app.payroll.mark-paid', $run), ['bank_account_id' => $bankAccount->id])->assertForbidden();
        $this->assertSame('approved', $run->fresh()->status);
    }
}
