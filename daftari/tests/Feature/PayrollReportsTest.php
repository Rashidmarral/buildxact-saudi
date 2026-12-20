<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollReportsTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $name = 'Rep Co.'): array
    {
        $company = Company::create(['name' => $name, 'slug' => 'rep-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function employee(Company $company, string $no, bool $saudi, ?int $cc = null, ?string $dept = null, float $basic = 5000): Employee
    {
        return Employee::create([
            'company_id' => $company->id, 'employee_number' => $no, 'full_name' => 'Emp '.$no, 'is_saudi' => $saudi,
            'hire_date' => now()->subYears(2)->toDateString(), 'status' => 'active', 'basic_salary' => $basic,
            'housing_allowance' => 1000, 'transport_allowance' => 0, 'other_allowance' => 0, 'cost_center_id' => $cc, 'department' => $dept,
        ]);
    }

    private function payrollRun(User $owner, bool $approve = true): PayrollRun
    {
        $this->actingAs($owner)->post(route('app.payroll.store'), [
            'period_month' => now()->month, 'period_year' => now()->year, 'pay_date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();
        $run = PayrollRun::latest('id')->first();
        if ($approve) {
            $this->actingAs($owner)->post(route('app.payroll.approve', $run))->assertSessionDoesntHaveErrors();
        }

        return $run->fresh();
    }

    public function test_register_groups_by_employee_and_totals_match_the_run(): void
    {
        [$company, $owner] = $this->company();
        $this->employee($company, 'E1', true);
        $this->employee($company, 'E2', false, null, null, 8000);
        $run = $this->payrollRun($owner);

        $response = $this->actingAs($owner)->get(route('app.payroll-reports.register'))->assertOk();
        $rows = $response->viewData('rows');
        $totals = $response->viewData('totals');

        $this->assertCount(2, $rows);
        $this->assertEqualsWithDelta((float) $run->total_gross, $totals['gross'], 0.001);
        $this->assertEqualsWithDelta((float) $run->total_net, $totals['net'], 0.001);
        $this->assertEqualsWithDelta((float) $run->total_gosi_employee, $totals['gosi'], 0.001);
    }

    public function test_register_groups_by_department_and_cost_centre(): void
    {
        [$company, $owner] = $this->company();
        $cc = CostCenter::create(['company_id' => $company->id, 'code' => 'OPS', 'name' => 'Operations', 'type' => 'department', 'is_active' => true]);
        $this->employee($company, 'E1', true, $cc->id, 'Operations');
        $this->employee($company, 'E2', true, $cc->id, 'Operations');
        $this->employee($company, 'E3', true, null, null);
        $this->payrollRun($owner);

        $byDept = $this->actingAs($owner)->get(route('app.payroll-reports.register', ['group' => 'department']))->viewData('rows');
        $this->assertCount(2, $byDept);
        $this->assertSame(2, $byDept->firstWhere('label', 'Operations')['people']);

        $byCc = $this->actingAs($owner)->get(route('app.payroll-reports.register', ['group' => 'cost_centre']))->viewData('rows');
        $this->assertCount(2, $byCc);
        $this->assertSame(2, $byCc->first(fn ($r) => str_starts_with($r['label'], 'OPS'))['people']);
    }

    public function test_drafts_are_not_counted(): void
    {
        [$company, $owner] = $this->company();
        $this->employee($company, 'E1', true);
        $this->payrollRun($owner, false);

        $rows = $this->actingAs($owner)->get(route('app.payroll-reports.register'))->assertOk()->viewData('rows');
        $this->assertCount(0, $rows);
    }

    public function test_gosi_report_splits_saudi_and_non_saudi(): void
    {
        [$company, $owner] = $this->company();
        $this->employee($company, 'E1', true);
        $this->employee($company, 'E2', false);
        $run = $this->payrollRun($owner);

        $response = $this->actingAs($owner)->get(route('app.payroll-reports.gosi'))->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['saudi_people']);
        $this->assertSame(1, $rows[0]['other_people']);
        $this->assertEqualsWithDelta((float) $run->total_gosi_employee, $rows[0]['employee'], 0.001);
        $this->assertEqualsWithDelta((float) $run->total_gosi_employer, $rows[0]['employer'], 0.001);
        $this->assertEqualsWithDelta($rows[0]['employee'] + $rows[0]['employer'], $rows[0]['total'], 0.001);
        // A Saudi employee carries a GOSI employee share; a non-Saudi one does not.
        $this->assertGreaterThan(0, $rows[0]['saudi_employee']);
        $this->assertEqualsWithDelta(0.0, $rows[0]['other_employee'], 0.001);
    }

    public function test_csv_exports_download(): void
    {
        [$company, $owner] = $this->company();
        $this->employee($company, 'E1', true);
        $this->payrollRun($owner);

        $this->actingAs($owner)->get(route('app.payroll-reports.register', ['export' => 'csv']))->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->actingAs($owner)->get(route('app.payroll-reports.gosi', ['export' => 'csv']))->assertOk();
    }

    public function test_another_companys_payroll_never_shows(): void
    {
        [$a, $ownerA] = $this->company('A');
        [$b, $ownerB] = $this->company('B');
        $this->employee($a, 'A1', true);
        $this->payrollRun($ownerA);

        $this->assertCount(0, $this->actingAs($ownerB)->get(route('app.payroll-reports.register'))->viewData('rows'));
        $this->assertCount(0, $this->actingAs($ownerB)->get(route('app.payroll-reports.gosi'))->viewData('rows'));
    }

    public function test_a_user_without_payroll_permission_is_blocked(): void
    {
        [$company] = $this->company();
        $viewer = User::factory()->create(['role' => 'viewer', 'company_id' => $company->id, 'status' => 'active']);

        $this->actingAs($viewer)->get(route('app.payroll-reports.register'))->assertForbidden();
    }
}
