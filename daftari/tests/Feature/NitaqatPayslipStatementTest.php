<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\User;
use App\Mail\PayslipMail;
use App\Mail\StatementMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NitaqatPayslipStatementTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompany(array $extra = []): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR'] + $extra);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $user = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $user];
    }

    private function employee(Company $company, string $name, bool $saudi, ?string $email = null): Employee
    {
        return Employee::create([
            'company_id' => $company->id, 'employee_number' => 'E'.uniqid(), 'full_name' => $name,
            'is_saudi' => $saudi, 'status' => 'active', 'email' => $email, 'basic_salary' => 5000, 'hire_date' => '2026-01-01',
        ]);
    }

    public function test_nitaqat_counts_percent_band_and_hires_needed(): void
    {
        [$company, $user] = $this->setupCompany();
        foreach ([true, true, false, false, false, false, false, false, false, false] as $i => $saudi) {
            $this->employee($company, "Emp $i", $saudi);
        }
        $this->employee($company, 'Gone', true)->update(['status' => 'terminated']);

        $this->actingAs($user)->put(route('app.nitaqat.update'), ['thresholds' => ['low_green' => 10, 'mid_green' => 20, 'high_green' => 30]])->assertSessionHasNoErrors();

        $response = $this->actingAs($user)->get(route('app.nitaqat.index'))->assertOk();
        $response->assertSee('20.00%')->assertSee('Mid green');
        // 2/10 = 20%; to reach 30% need x with (2+x)/(10+x) >= .3 → x = 1.43 → 2.
        $response->assertSee('you need 2 more Saudi');
    }

    public function test_nitaqat_rejects_thresholds_that_go_down_and_shows_red_below_lowest(): void
    {
        [$company, $user] = $this->setupCompany();
        $this->employee($company, 'A', true);
        $this->employee($company, 'B', false);
        $this->employee($company, 'C', false);
        $this->employee($company, 'D', false);

        $this->actingAs($user)->put(route('app.nitaqat.update'), ['thresholds' => ['low_green' => 30, 'mid_green' => 20]])->assertSessionHasErrors('thresholds');

        $this->actingAs($user)->put(route('app.nitaqat.update'), ['thresholds' => ['low_green' => 30]]);
        $this->actingAs($user)->get(route('app.nitaqat.index'))->assertSee('Red');
    }

    public function test_payslip_email_requires_approved_run_and_an_email(): void
    {
        Mail::fake();
        [$company, $user] = $this->setupCompany();
        $withMail = $this->employee($company, 'Has Mail', true, 'a@example.com');
        $noMail = $this->employee($company, 'No Mail', true);
        $run = PayrollRun::create(['company_id' => $company->id, 'run_number' => 'PR-1', 'period_month' => 6, 'period_year' => 2026, 'pay_date' => '2026-06-30', 'status' => 'draft', 'created_by' => $user->id]);
        $item1 = PayrollRunItem::create(['company_id' => $company->id, 'payroll_run_id' => $run->id, 'employee_id' => $withMail->id, 'basic_salary' => 5000, 'net_pay' => 5000]);
        $item2 = PayrollRunItem::create(['company_id' => $company->id, 'payroll_run_id' => $run->id, 'employee_id' => $noMail->id, 'basic_salary' => 5000, 'net_pay' => 5000]);

        $this->actingAs($user)->post(route('app.payroll.items.email-payslip', [$run, $item1]))->assertSessionHasErrors('payslip');
        Mail::assertNothingQueued();

        $run->update(['status' => 'approved']);
        $this->actingAs($user)->post(route('app.payroll.items.email-payslip', [$run, $item2]))->assertSessionHasErrors('payslip');
        $this->actingAs($user)->post(route('app.payroll.items.email-payslip', [$run, $item1]))->assertSessionHas('status');
        Mail::assertQueued(PayslipMail::class, 1);

        $this->actingAs($user)->post(route('app.payroll.email-payslips', $run))->assertSessionHas('status');
        Mail::assertQueued(PayslipMail::class, 2);
    }

    public function test_scheduled_statements_go_to_clients_who_owe_once_per_month_on_the_chosen_day(): void
    {
        Mail::fake();
        $this->travelTo(now()->setDay(5));
        [$company, $user] = $this->setupCompany(['auto_statements_enabled' => true, 'auto_statements_day' => 5]);
        $owes = Client::create(['company_id' => $company->id, 'name' => 'Owes', 'email' => 'owes@example.com']);
        $square = Client::create(['company_id' => $company->id, 'name' => 'Square', 'email' => 'sq@example.com']);
        Client::create(['company_id' => $company->id, 'name' => 'NoMail']);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $owes->id, 'invoice_number' => 'INV-1', 'issue_date' => now()->subDays(10),
            'due_date' => now()->addDays(20), 'status' => 'sent', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
            'discount_type' => 'fixed', 'discount_value' => 0,
        ]);

        $this->artisan('statements:send-scheduled')->assertSuccessful();
        Mail::assertQueued(StatementMail::class, fn ($m) => $m->hasTo('owes@example.com'));
        Mail::assertQueued(StatementMail::class, 1);

        $this->artisan('statements:send-scheduled')->assertSuccessful();
        Mail::assertQueued(StatementMail::class, 1);

        $this->travelTo(now()->setDay(6));
        $company->update(['auto_statements_day' => 5]);
        $owes->update(['last_auto_statement_at' => null]);
        $this->artisan('statements:send-scheduled')->assertSuccessful();
        Mail::assertQueued(StatementMail::class, 1);
    }
}
