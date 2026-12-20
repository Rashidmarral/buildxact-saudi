<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollCostCenterTest extends TestCase
{
    use RefreshDatabase;

    private function company(): array
    {
        $company = Company::create(['name' => 'CC Co.', 'slug' => 'cc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function employee(Company $company, string $no, ?int $costCenterId, float $basic = 5000): Employee
    {
        return Employee::create([
            'company_id' => $company->id, 'employee_number' => $no, 'full_name' => 'Emp '.$no, 'is_saudi' => false,
            'hire_date' => now()->subYear()->toDateString(), 'status' => 'active', 'basic_salary' => $basic,
            'housing_allowance' => 1000, 'transport_allowance' => 0, 'other_allowance' => 0, 'cost_center_id' => $costCenterId,
        ]);
    }

    private function runAndApprove(User $owner): PayrollRun
    {
        $this->actingAs($owner)->post(route('app.payroll.store'), [
            'period_month' => now()->month, 'period_year' => now()->year, 'pay_date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();
        $run = PayrollRun::latest('id')->first();
        $this->actingAs($owner)->post(route('app.payroll.approve', $run))->assertSessionDoesntHaveErrors();

        return $run->fresh();
    }

    public function test_salary_cost_is_split_by_cost_centre_and_the_entry_stays_balanced(): void
    {
        [$company, $owner] = $this->company();
        $sales = CostCenter::create(['company_id' => $company->id, 'code' => 'SAL', 'name' => 'Sales', 'type' => 'department', 'is_active' => true]);
        $ops = CostCenter::create(['company_id' => $company->id, 'code' => 'OPS', 'name' => 'Operations', 'type' => 'department', 'is_active' => true]);
        $this->employee($company, 'E1', $sales->id, 5000);
        $this->employee($company, 'E2', $ops->id, 8000);
        $this->employee($company, 'E3', null, 3000);

        $run = $this->runAndApprove($owner);
        $entry = JournalEntry::where('source_type', 'payroll_run')->where('source_id', $run->id)->firstOrFail();
        $lines = $entry->lines()->get();

        $this->assertEqualsWithDelta((float) $lines->sum('debit'), (float) $lines->sum('credit'), 0.001);

        $salaryAccount = Account::find(AccountMapping::where('company_id', $company->id)->where('key', 'SALARY_EXPENSE')->value('account_id'));
        $salaryDebits = $lines->where('account_id', $salaryAccount->id)->where('debit', '>', 0);
        $this->assertSame(3, $salaryDebits->count());
        $this->assertEqualsWithDelta((float) $run->total_gross, (float) $salaryDebits->sum('debit'), 0.001);

        $byCentre = $salaryDebits->groupBy(fn ($l) => (int) $l->cost_center_id)->map(fn ($g) => round((float) $g->sum('debit'), 2));
        $this->assertEqualsWithDelta(6000.0, $byCentre[$sales->id], 0.001);
        $this->assertEqualsWithDelta(9000.0, $byCentre[$ops->id], 0.001);
        $this->assertEqualsWithDelta(4000.0, $byCentre[0], 0.001);
    }

    public function test_untagged_employees_post_exactly_as_before(): void
    {
        [$company, $owner] = $this->company();
        $this->employee($company, 'E1', null);
        $this->employee($company, 'E2', null);

        $run = $this->runAndApprove($owner);
        $entry = JournalEntry::where('source_type', 'payroll_run')->where('source_id', $run->id)->firstOrFail();

        $this->assertSame(0, $entry->lines()->whereNotNull('cost_center_id')->count());
        $this->assertSame(4, $entry->lines()->count());
    }

    public function test_cancelling_the_run_reverses_the_cost_centre_tags(): void
    {
        [$company, $owner] = $this->company();
        $cc = CostCenter::create(['company_id' => $company->id, 'code' => 'SAL', 'name' => 'Sales', 'type' => 'department', 'is_active' => true]);
        $this->employee($company, 'E1', $cc->id);

        $run = $this->runAndApprove($owner);
        $this->actingAs($owner)->post(route('app.payroll.cancel', $run))->assertSessionDoesntHaveErrors();

        $reversal = JournalEntry::where('source_type', 'payroll_run_reversal')->where('source_id', $run->id)->first();
        $this->assertNotNull($reversal);
        $this->assertGreaterThan(0, $reversal->lines()->where('cost_center_id', $cc->id)->where('credit', '>', 0)->count());
    }

    public function test_employee_form_rejects_another_companys_cost_centre(): void
    {
        [$company, $owner] = $this->company();
        [$other] = $this->company();
        $foreign = CostCenter::create(['company_id' => $other->id, 'code' => 'X', 'name' => 'Foreign', 'type' => 'department', 'is_active' => true]);

        $this->actingAs($owner)->post(route('app.employees.store'), [
            'full_name' => 'New Hire', 'hire_date' => now()->toDateString(), 'basic_salary' => 4000, 'employment_type' => 'full_time',
            'is_saudi' => '0', 'cost_center_id' => $foreign->id,
        ])->assertSessionHasErrors('cost_center_id');
    }

    public function test_employee_form_lists_this_companys_cost_centres(): void
    {
        [$company, $owner] = $this->company();
        CostCenter::create(['company_id' => $company->id, 'code' => 'SAL', 'name' => 'Sales Dept', 'type' => 'department', 'is_active' => true]);

        $this->actingAs($owner)->get(route('app.employees.create'))->assertOk()->assertSee('Sales Dept')->assertSee('name="cost_center_id"', false);
    }
}
