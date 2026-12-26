<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Models\VatReturnPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use App\Notifications\GenericNotification;
use Tests\TestCase;

class VatFilingReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setUpCompany(string $freq = 'quarterly'): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'vat_number' => '300000000000003', 'vat_filing_frequency' => $freq]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_reminds_a_week_before_then_the_day_before_then_when_overdue_once_each(): void
    {
        Notification::fake();
        [$company, $owner] = $this->setUpCompany();

        // Q1 2027 ends 31 Mar; due 30 Apr.
        Carbon::setTestNow('2027-04-20 08:00');
        $this->artisan('vat:send-filing-reminders')->assertSuccessful();
        Notification::assertNothingSent();

        Carbon::setTestNow('2027-04-24 08:00');
        $this->artisan('vat:send-filing-reminders');
        $this->artisan('vat:send-filing-reminders');
        Notification::assertSentToTimes($owner, GenericNotification::class, 1);

        Carbon::setTestNow('2027-04-29 08:00');
        $this->artisan('vat:send-filing-reminders');
        Notification::assertSentToTimes($owner, GenericNotification::class, 2);

        Carbon::setTestNow('2027-05-03 08:00');
        $this->artisan('vat:send-filing-reminders');
        $this->artisan('vat:send-filing-reminders');
        Notification::assertSentToTimes($owner, GenericNotification::class, 3);
    }

    public function test_nothing_when_the_return_is_recorded_or_long_overdue_or_no_vat_number(): void
    {
        Notification::fake();
        [$company, $owner] = $this->setUpCompany();
        Carbon::setTestNow('2027-04-26 08:00');

        VatReturnPeriod::create([
            'company_id' => $company->id, 'period_start' => '2027-01-01', 'period_end' => '2027-03-31',
            'output_tax' => 0, 'input_tax_purchases' => 0, 'expense_tax' => 0, 'net_recoverable_input_tax' => 0,
            'credit_brought_forward' => 0, 'amount_payable' => 0, 'credit_carried_forward' => 0,
        ]);
        $this->artisan('vat:send-filing-reminders');
        Notification::assertNothingSent();

        VatReturnPeriod::query()->delete();
        Carbon::setTestNow('2027-07-01 08:00'); // > 45 days past the 30 Apr deadline, and Q2 is not yet due
        $this->artisan('vat:send-filing-reminders');
        Notification::assertNothingSent();

        $company->update(['vat_number' => null]);
        Carbon::setTestNow('2027-04-26 08:00');
        $this->artisan('vat:send-filing-reminders');
        Notification::assertNothingSent();
    }

    public function test_monthly_filers_are_reminded_for_the_previous_month(): void
    {
        Notification::fake();
        [, $owner] = $this->setUpCompany('monthly');

        // March ends 31 Mar; due 30 Apr.
        Carbon::setTestNow('2027-04-25 08:00');
        $this->artisan('vat:send-filing-reminders');
        Notification::assertSentToTimes($owner, GenericNotification::class, 1);
    }
}
