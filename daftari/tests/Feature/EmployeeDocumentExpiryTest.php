<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmployeeDocumentExpiryTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function employee(Company $c, array $extra = []): Employee
    {
        return Employee::create($extra + ['company_id' => $c->id, 'employee_number' => 'E'.uniqid(), 'full_name' => 'Sara', 'hire_date' => '2024-01-01', 'basic_salary' => 5000, 'status' => 'active']);
    }

    public function test_document_dates_save_from_the_employee_form(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $e = $this->employee($company);
        $this->actingAs($owner)->put(route('app.employees.update', $e), [
            'full_name' => 'Sara', 'hire_date' => '2024-01-01', 'basic_salary' => 5000,
            'iqama_expiry_date' => '2027-05-01', 'passport_expiry_date' => '2029-01-01', 'passport_number' => 'P123',
        ])->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertSame('2027-05-01', $e->iqama_expiry_date->toDateString());
        $this->assertSame('P123', $e->passport_number);
    }

    public function test_page_lists_expired_and_soon_but_not_far_or_inactive(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $this->employee($company, ['full_name' => 'Expired Ed', 'iqama_expiry_date' => now()->subDays(5)]);
        $this->employee($company, ['full_name' => 'Soon Sue', 'passport_expiry_date' => now()->addDays(20)]);
        $this->employee($company, ['full_name' => 'Far Fay', 'passport_expiry_date' => now()->addDays(400)]);
        $this->employee($company, ['full_name' => 'Gone Gus', 'iqama_expiry_date' => now()->subDays(5), 'status' => 'terminated']);

        $this->actingAs($owner)->get(route('app.employee-documents.index'))
            ->assertOk()->assertSee('Expired Ed')->assertSee('Soon Sue')->assertDontSee('Far Fay')->assertDontSee('Gone Gus');
        $this->get(route('app.employee-documents.index', ['days' => 30]))->assertOk()->assertSee('Soon Sue');
    }

    public function test_weekly_digest_goes_to_payroll_users_once_a_week(): void
    {
        Notification::fake();
        [$company, $owner] = $this->setUpCompany();
        $this->employee($company, ['iqama_expiry_date' => now()->addDays(10)]);

        $this->artisan('employees:send-document-expiry-reminders')->assertSuccessful();
        $this->artisan('employees:send-document-expiry-reminders');
        Notification::assertSentToTimes($owner, GenericNotification::class, 1);

        $this->travel(8)->days();
        $this->artisan('employees:send-document-expiry-reminders');
        Notification::assertSentToTimes($owner, GenericNotification::class, 2);
    }

    public function test_no_digest_when_nothing_is_expiring(): void
    {
        Notification::fake();
        [$company] = $this->setUpCompany();
        $this->employee($company, ['iqama_expiry_date' => now()->addDays(300)]);

        $this->artisan('employees:send-document-expiry-reminders');
        Notification::assertNothingSent();
    }
}
