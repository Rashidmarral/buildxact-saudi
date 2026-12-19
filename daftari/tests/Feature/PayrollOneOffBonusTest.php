<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PayrollOneOffBonusTest extends TestCase
{
    use RefreshDatabase;

    private function setupRun(): array
    {
        $company = Company::create(['name' => 'Bonus Co.', 'slug' => 'bonus-'.uniqid(), 'status' => 'active']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        Employee::create([
            'company_id' => $company->id, 'employee_number' => 'EMP-1', 'full_name' => 'Bonus Employee',
            'is_saudi' => false, 'hire_date' => now()->subYear()->toDateString(), 'status' => 'active',
            'basic_salary' => 5000, 'housing_allowance' => 1000, 'transport_allowance' => 0, 'other_allowance' => 0,
        ]);
        $this->actingAs($owner)->post(route('app.payroll.store'), [
            'period_month' => now()->month, 'period_year' => now()->year, 'pay_date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();
        $run = PayrollRun::latest('id')->first();

        return [$owner, $run, $run->items()->first()];
    }

    private function update($owner, $run, $item, array $extra)
    {
        return $this->actingAs($owner)->post(route('app.payroll.items.update', [$run, $item]), $extra + [
            'other_deductions' => $item->other_deductions, 'days_worked' => $item->days_worked,
        ]);
    }

    public function test_a_bonus_adds_to_gross_and_net_but_not_to_gosi(): void
    {
        [$owner, $run, $item] = $this->setupRun();
        $gross = (float) $item->gross_salary;
        $net = (float) $item->net_salary;
        $gosi = (float) $item->gosi_employee_contribution;

        $this->update($owner, $run, $item, ['bonus_amount' => 750, 'bonus_note' => 'Project bonus'])->assertSessionDoesntHaveErrors();

        $item->refresh();
        $this->assertEqualsWithDelta($gross + 750, (float) $item->gross_salary, 0.001);
        $this->assertEqualsWithDelta($net + 750, (float) $item->net_salary, 0.001);
        $this->assertEqualsWithDelta($gosi, (float) $item->gosi_employee_contribution, 0.001);
        $this->assertSame('Project bonus', $item->bonus_note);
        $this->assertEqualsWithDelta($gross + 750, (float) $run->fresh()->total_gross, 0.001);
    }

    public function test_editing_the_bonus_again_replaces_it_instead_of_stacking(): void
    {
        [$owner, $run, $item] = $this->setupRun();
        $gross = (float) $item->gross_salary;

        $this->update($owner, $run, $item, ['bonus_amount' => 500]);
        $this->update($owner, $run, $item->fresh(), ['bonus_amount' => 200]);
        $this->assertEqualsWithDelta($gross + 200, (float) $item->fresh()->gross_salary, 0.001);

        $this->update($owner, $run, $item->fresh(), ['bonus_amount' => 0]);
        $item->refresh();
        $this->assertEqualsWithDelta($gross, (float) $item->gross_salary, 0.001);
        $this->assertNull($item->bonus_note);
    }

    public function test_saving_deductions_alone_keeps_an_existing_bonus(): void
    {
        [$owner, $run, $item] = $this->setupRun();
        $gross = (float) $item->gross_salary;
        $this->update($owner, $run, $item, ['bonus_amount' => 400]);

        $this->actingAs($owner)->post(route('app.payroll.items.update', [$run, $item->fresh()]), [
            'other_deductions' => 50, 'days_worked' => 30,
        ])->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta($gross + 400, (float) $item->fresh()->gross_salary, 0.001);
    }

    public function test_an_approved_run_cannot_take_a_bonus(): void
    {
        [$owner, $run, $item] = $this->setupRun();
        $this->actingAs($owner)->post(route('app.payroll.approve', $run))->assertSessionDoesntHaveErrors();

        $this->update($owner, $run->fresh(), $item, ['bonus_amount' => 100])->assertSessionHasErrors('payroll_run');
        $this->assertEquals(0, (float) $item->fresh()->bonus_amount);
    }

    public function test_the_approval_journal_includes_the_bonus_and_balances(): void
    {
        [$owner, $run, $item] = $this->setupRun();
        $this->update($owner, $run, $item, ['bonus_amount' => 1000]);
        $this->actingAs($owner)->post(route('app.payroll.approve', $run))->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('source_type', 'payroll_run')->where('source_id', $run->id)->with('lines')->first();
        $this->assertNotNull($entry);
        $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'), 0.005);
        $this->assertEqualsWithDelta((float) $run->fresh()->total_gross, (float) $entry->lines->where('debit', '>', 0)->sum('debit') - (float) $run->fresh()->total_gosi_employer, 0.005);
    }

    public function test_the_payslip_and_wps_file_show_the_bonus(): void
    {
        [$owner, $run, $item] = $this->setupRun();
        $this->update($owner, $run, $item, ['bonus_amount' => 600, 'bonus_note' => 'Eid bonus']);
        $item = $item->fresh()->load('employee');

        $html = view('user.payroll.payslip-pdf', ['payrollRun' => $run->fresh(), 'item' => $item, 'company' => $run->company] + ['embed' => fn () => null])->render();
        $this->assertStringContainsString('Eid bonus', $html);

        $item->employee->forceFill(['iban' => 'SA0380000000608010167519', 'national_id' => '2123456789'])->save();
        $line = (new \App\Services\Payroll\WpsSifExporter)->export($run->company, $run->fresh());
        $this->assertStringContainsString('600.00', $line);
    }
}
