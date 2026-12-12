<?php

namespace Tests\Feature\Payroll;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AttendanceEntry;
use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceOvertimeTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'AT Co.', 'slug' => 'at-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $plan = Plan::create(['name' => 'P', 'slug' => 'p-'.uniqid(), 'price' => 0, 'is_active' => true, 'has_payroll' => true]);
        Subscription::create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $employee = Employee::create([
            'company_id' => $company->id, 'employee_number' => 'E1', 'full_name' => 'Ali', 'status' => 'active',
            'is_saudi' => true, 'basic_salary' => 6000, 'housing_allowance' => 1500, 'transport_allowance' => 500, 'other_allowance' => 0,
            'hire_date' => '2025-01-01',
        ]);

        return [$company, $owner, $employee];
    }

    public function test_attendance_is_saved_and_cleared_when_zero(): void
    {
        [, $owner, $employee] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.attendance.store'), [
            'month' => 3, 'year' => 2027,
            'rows' => [$employee->id => ['absence_days' => 2, 'overtime_hours' => 10, 'notes' => 'x']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, AttendanceEntry::count());

        $this->actingAs($owner)->post(route('app.attendance.store'), [
            'month' => 3, 'year' => 2027,
            'rows' => [$employee->id => ['absence_days' => 0, 'overtime_hours' => 0, 'notes' => '']],
        ]);
        $this->assertSame(0, AttendanceEntry::count());
        $this->actingAs($owner)->get(route('app.attendance.index', ['month' => 3, 'year' => 2027]))->assertOk()->assertSee('Ali');
    }

    public function test_payroll_prorates_absence_and_pays_overtime(): void
    {
        [, $owner, $employee] = $this->setUpAll();

        AttendanceEntry::create(['company_id' => $employee->company_id, 'employee_id' => $employee->id, 'period_month' => 3, 'period_year' => 2027, 'absence_days' => 3, 'overtime_hours' => 16]);

        $this->actingAs($owner)->post(route('app.payroll.store'), ['period_month' => 3, 'period_year' => 2027, 'pay_date' => '2027-03-28'])
            ->assertSessionHasNoErrors();

        $item = PayrollRun::firstOrFail()->items()->firstOrFail();
        // full gross 8000: absence 3 days = 800; overtime 6000/30/8*16*1.5 = 600.
        $this->assertEquals(800.0, (float) $item->absence_deduction);
        $this->assertEquals(600.0, (float) $item->overtime_pay);
        $this->assertEquals(7800.0, (float) $item->gross_salary);
        $this->assertSame(27, (int) $item->days_worked);
        $this->assertEquals(7800.0, (float) PayrollRun::first()->total_gross);
    }

    public function test_no_attendance_leaves_payroll_unchanged_and_locked_month_refuses_edits(): void
    {
        [, $owner, $employee] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.payroll.store'), ['period_month' => 4, 'period_year' => 2027, 'pay_date' => '2027-04-28']);
        $item = PayrollRun::firstOrFail()->items()->firstOrFail();
        $this->assertEquals(8000.0, (float) $item->gross_salary);
        $this->assertSame(30, (int) $item->days_worked);

        PayrollRun::first()->update(['status' => 'approved']);
        $this->actingAs($owner)->post(route('app.attendance.store'), [
            'month' => 4, 'year' => 2027, 'rows' => [$employee->id => ['absence_days' => 1]],
        ])->assertSessionHasErrors('rows');
        $this->assertSame(0, AttendanceEntry::count());
    }

    public function test_custom_overtime_multiplier_from_settings_is_used(): void
    {
        [$company, $owner, $employee] = $this->setUpAll();
        $company->update(['overtime_multiplier' => 2]);
        AttendanceEntry::create(['company_id' => $company->id, 'employee_id' => $employee->id, 'period_month' => 5, 'period_year' => 2027, 'absence_days' => 0, 'overtime_hours' => 8]);

        $this->actingAs($owner->fresh())->post(route('app.payroll.store'), ['period_month' => 5, 'period_year' => 2027, 'pay_date' => '2027-05-28']);

        $this->assertEquals(400.0, (float) PayrollRun::first()->items()->first()->overtime_pay); // 6000/30/8*8*2
    }
}
