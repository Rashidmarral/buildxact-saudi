<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EndOfServiceSettlement;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Services\Payroll\LeaveRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class EndOfServiceLeavePayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function world(float $salary = 9000, string $hired = '2024-03-10'): array
    {
        Carbon::setTestNow('2027-03-10');
        $company = Company::create(['name' => 'LV Co', 'slug' => 'lv-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $employee = Employee::create(['company_id' => $company->id, 'employee_number' => 'E1', 'full_name' => 'Khalid', 'hire_date' => $hired, 'basic_salary' => $salary, 'status' => 'active', 'is_saudi' => false]);
        $this->actingAs($owner);

        return [$company, $owner, $employee];
    }

    private function entry(Company $c, EndOfServiceSettlement $s): JournalEntry
    {
        return JournalEntry::withoutGlobalScopes()->where('company_id', $c->id)->where('source_type', 'end_of_service_settlement')->where('source_id', $s->id)->firstOrFail();
    }

    public function test_unused_leave_is_paid_at_basic_over_30_per_day_and_posted_balanced(): void
    {
        [$company, , $employee] = $this->world();
        $balance = app(LeaveRequestService::class)->balance($employee, Carbon::parse('2027-03-10'))['balance'];
        $this->assertGreaterThan(0, $balance);

        $this->post(route('app.employees.terminate', $employee), ['termination_date' => '2027-03-10', 'reason' => 'termination', 'pay_unused_leave' => '1'])->assertRedirect();

        $s = EndOfServiceSettlement::firstOrFail();
        $this->assertEquals(round($balance, 2), (float) $s->leave_days);
        $this->assertEquals(round($balance * 9000 / 30, 2), (float) $s->leave_amount);

        $entry = $this->entry($company, $s);
        $this->assertEquals((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'));
        $this->assertEquals(round((float) $s->gratuity_amount + (float) $s->leave_amount, 2), round((float) $entry->lines->sum('debit'), 2));

        $payable = Account::where('company_id', $company->id)->where('code', '2270')->firstOrFail();
        $this->assertEquals((float) $s->leave_amount, (float) $entry->lines->where('account_id', $payable->id)->sum('credit'));
    }

    public function test_leave_already_taken_reduces_the_payout(): void
    {
        [$company, , $employee] = $this->world();
        $full = app(LeaveRequestService::class)->balance($employee, Carbon::parse('2027-03-10'))['balance'];
        LeaveRequest::forceCreate(['company_id' => $company->id, 'employee_id' => $employee->id, 'type' => 'annual', 'start_date' => '2026-08-01', 'end_date' => '2026-08-10', 'days' => 10, 'status' => 'approved']);

        $this->post(route('app.employees.terminate', $employee), ['termination_date' => '2027-03-10', 'reason' => 'termination', 'pay_unused_leave' => '1'])->assertRedirect();

        $this->assertEquals(round($full - 10, 2), (float) EndOfServiceSettlement::firstOrFail()->leave_days);
    }

    public function test_opting_out_or_entering_days_by_hand(): void
    {
        [$company, , $employee] = $this->world();
        $this->post(route('app.employees.terminate', $employee), ['termination_date' => '2027-03-10', 'reason' => 'termination', 'pay_unused_leave' => '0'])->assertRedirect();
        $none = EndOfServiceSettlement::firstOrFail();
        $this->assertEquals(0.0, (float) $none->leave_amount);
        $this->assertEquals(0, $this->entry($company, $none)->lines->where('memo', 'like', '%leave%')->count());

        $e2 = Employee::create(['company_id' => $company->id, 'employee_number' => 'E2', 'full_name' => 'Omar', 'hire_date' => '2024-03-10', 'basic_salary' => 6000, 'status' => 'active', 'is_saudi' => true]);
        $this->post(route('app.employees.terminate', $e2), ['termination_date' => '2027-03-10', 'reason' => 'resignation', 'pay_unused_leave' => '1', 'leave_days' => '12'])->assertRedirect();
        $manual = EndOfServiceSettlement::where('employee_id', $e2->id)->firstOrFail();
        $this->assertEquals(12.0, (float) $manual->leave_days);
        $this->assertEquals(2400.0, (float) $manual->leave_amount);           // 12 x 6000 / 30
    }

    public function test_a_resignation_under_two_years_still_pays_unused_leave_even_with_no_gratuity(): void
    {
        [$company, , $employee] = $this->world(6000, '2026-09-01');           // ~6 months: no gratuity on resignation
        $this->post(route('app.employees.terminate', $employee), ['termination_date' => '2027-03-10', 'reason' => 'resignation', 'pay_unused_leave' => '1'])->assertRedirect();

        $s = EndOfServiceSettlement::firstOrFail();
        $this->assertEquals(0.0, (float) $s->gratuity_amount);
        $this->assertGreaterThan(0, (float) $s->leave_amount);
        $this->assertEquals(round((float) $s->leave_amount, 2), round((float) $this->entry($company, $s)->lines->sum('debit'), 2));
    }
}
