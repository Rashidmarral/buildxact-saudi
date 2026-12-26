<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\Payroll\EndOfServiceCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * External accounts review finding (EX-14/CJE-08): the app only ever
 * computed end-of-service gratuity when an employee was actually
 * terminated — there was no way to get a year-end accrual figure for a
 * still-employed staff member without ending their employment. This
 * read-only preview reuses EndOfServiceCalculator (the same one
 * Employee::terminate() uses) assuming full entitlement as of a chosen
 * date, with nothing posted or changed.
 */
class EndOfServiceEstimateTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'EOSB Co.', 'slug' => 'eosb-'.uniqid()]);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_it_estimates_full_entitlement_for_an_active_employee_as_of_today(): void
    {
        $owner = $this->makeOwner();
        $hireDate = now()->subYears(3)->startOfDay();
        Employee::create([
            'company_id' => $owner->company_id, 'employee_number' => 'EMP-1', 'full_name' => 'Ahmed Ali',
            'hire_date' => $hireDate, 'basic_salary' => 10000, 'status' => 'active', 'is_saudi' => false,
        ]);

        // Full entitlement (termination reason), not a resignation-discounted
        // figure — resignation at 3 years would only be 1/3 of this.
        $expected = (new EndOfServiceCalculator)->calculate(10000, $hireDate, now()->endOfDay(), EndOfServiceCalculator::REASON_TERMINATION);

        $response = $this->actingAs($owner)->get(route('app.employees.end-of-service-estimate'));

        $response->assertOk()->assertSee('Ahmed Ali');
        $response->assertSee(number_format($expected['gratuity_amount'], 2));
    }

    public function test_the_employee_status_and_the_ledger_are_both_untouched(): void
    {
        $owner = $this->makeOwner();
        $employee = Employee::create([
            'company_id' => $owner->company_id, 'employee_number' => 'EMP-1', 'full_name' => 'Sara Fahad',
            'hire_date' => now()->subYears(6), 'basic_salary' => 8000, 'status' => 'active', 'is_saudi' => true,
        ]);

        $this->actingAs($owner)->get(route('app.employees.end-of-service-estimate'))->assertOk();

        $this->assertSame('active', $employee->fresh()->status);
        $this->assertSame(0, \App\Models\EndOfServiceSettlement::count());
        $this->assertSame(0, \App\Models\JournalEntry::count());
    }

    public function test_a_terminated_employee_is_excluded_from_the_estimate(): void
    {
        $owner = $this->makeOwner();
        Employee::create([
            'company_id' => $owner->company_id, 'employee_number' => 'EMP-1', 'full_name' => 'Former Employee',
            'hire_date' => now()->subYears(5), 'basic_salary' => 9000, 'status' => 'terminated', 'is_saudi' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('app.employees.end-of-service-estimate'));

        $response->assertOk()->assertDontSee('Former Employee');
    }

    public function test_the_as_of_date_changes_the_estimate(): void
    {
        $owner = $this->makeOwner();
        $hireDate = now()->subYears(2)->startOfDay();
        Employee::create([
            'company_id' => $owner->company_id, 'employee_number' => 'EMP-1', 'full_name' => 'Ahmed Ali',
            'hire_date' => $hireDate, 'basic_salary' => 10000, 'status' => 'active', 'is_saudi' => false,
        ]);

        $asOf = now()->addYear();
        $expected = (new EndOfServiceCalculator)->calculate(10000, $hireDate, $asOf->copy()->endOfDay(), EndOfServiceCalculator::REASON_TERMINATION);

        $laterResponse = $this->actingAs($owner)->get(route('app.employees.end-of-service-estimate', [
            'as_of' => $asOf->toDateString(),
        ]));

        $laterResponse->assertOk()->assertSee(number_format($expected['gratuity_amount'], 2));
    }
}
