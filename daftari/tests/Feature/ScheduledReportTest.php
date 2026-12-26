<?php

namespace Tests\Feature;

use App\Mail\ScheduledReportMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\ScheduledReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ScheduledReportTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Rep Co', 'slug' => 'rep-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_schedules_are_validated_and_stored_with_cleaned_recipients(): void
    {
        [, $owner] = $this->setUpCompany();

        $this->actingAs($owner)->post(route('app.scheduled-reports.store'), ['report' => 'balance_sheet', 'frequency' => 'monthly', 'send_day' => 1, 'recipients' => 'A@Example.com; b@example.com, a@example.com'])->assertSessionDoesntHaveErrors();
        $this->assertSame('a@example.com, b@example.com', ScheduledReport::firstOrFail()->recipients);

        $this->actingAs($owner)->post(route('app.scheduled-reports.store'), ['report' => 'balance_sheet', 'frequency' => 'monthly', 'send_day' => 1, 'recipients' => 'not-an-email'])->assertSessionHasErrors('recipients');
        $this->actingAs($owner)->post(route('app.scheduled-reports.store'), ['report' => 'balance_sheet', 'frequency' => 'monthly', 'send_day' => 1, 'recipients' => 'a@x.com,b@x.com,c@x.com,d@x.com,e@x.com,f@x.com'])->assertSessionHasErrors('recipients');
        $this->actingAs($owner)->post(route('app.scheduled-reports.store'), ['report' => 'balance_sheet', 'frequency' => 'weekly', 'send_day' => 9, 'recipients' => 'a@x.com'])->assertSessionHasErrors('send_day');
        $this->actingAs($owner)->post(route('app.scheduled-reports.store'), ['report' => 'secret_report', 'frequency' => 'weekly', 'send_day' => 1, 'recipients' => 'a@x.com'])->assertSessionHasErrors('report');
        $this->assertSame(1, ScheduledReport::count());
    }

    public function test_the_daily_job_sends_only_what_is_due_today_and_only_once(): void
    {
        Mail::fake();
        [$company] = $this->setUpCompany();
        Carbon::setTestNow('2026-03-02 09:00:00'); // a Monday, day 2 of the month
        ScheduledReport::create(['company_id' => $company->id, 'report' => 'income_statement', 'frequency' => 'weekly', 'send_day' => 1, 'recipients' => 'a@example.com, b@example.com']);
        ScheduledReport::create(['company_id' => $company->id, 'report' => 'balance_sheet', 'frequency' => 'monthly', 'send_day' => 15, 'recipients' => 'a@example.com']);
        ScheduledReport::create(['company_id' => $company->id, 'report' => 'receivables_aging', 'frequency' => 'weekly', 'send_day' => 1, 'recipients' => 'a@example.com', 'is_active' => false]);

        $this->artisan('reports:send-scheduled')->assertSuccessful();
        Mail::assertQueued(ScheduledReportMail::class, 2); // one weekly report to two recipients

        $this->artisan('reports:send-scheduled')->assertSuccessful();
        Mail::assertQueued(ScheduledReportMail::class, 2); // not repeated the same day
        Carbon::setTestNow();
    }

    public function test_every_report_builds_with_real_figures_and_a_formula_safe_csv(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $client = Client::create(['company_id' => $company->id, 'name' => '=cmd|calc']);
        Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'I-1', 'issue_date' => now()->subDays(40), 'due_date' => now()->subDays(40), 'status' => 'sent', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'discount_type' => 'fixed', 'discount_value' => 0]);

        $builder = app(\App\Services\Reports\ScheduledReportBuilder::class);
        foreach (array_keys(ScheduledReport::REPORTS) as $key) {
            $s = new ScheduledReport(['company_id' => $company->id, 'report' => $key, 'frequency' => 'monthly', 'send_day' => 1, 'recipients' => 'a@example.com']);
            $report = $builder->build($s, $company, now());
            $this->assertNotEmpty($report['rows'], $key);
        }

        $aging = $builder->build(new ScheduledReport(['report' => 'receivables_aging', 'frequency' => 'monthly', 'send_day' => 1]), $company, now());
        $rows = collect($aging['rows'])->mapWithKeys(fn ($r) => [trim($r[0]) => $r[1]]);
        $this->assertEquals(115, $rows['31–60 days']);
        $this->assertEquals(115, $rows['Total outstanding']);

        $mail = new ScheduledReportMail($company, $aging);
        $this->assertStringContainsString("\"'=cmd|calc\"", $mail->csv(), 'a client named like a formula must not become one');
        $this->assertCount(1, $mail->attachments());
    }

    public function test_send_now_pause_delete_and_company_isolation(): void
    {
        Mail::fake();
        [$company, $owner] = $this->setUpCompany();
        $s = ScheduledReport::create(['company_id' => $company->id, 'report' => 'balance_sheet', 'frequency' => 'monthly', 'send_day' => 1, 'recipients' => 'a@example.com']);

        $this->actingAs($owner)->post(route('app.scheduled-reports.send-now', $s))->assertSessionHas('status');
        Mail::assertQueued(ScheduledReportMail::class, 1);
        $this->assertNotNull($s->fresh()->last_sent_at);

        $this->actingAs($owner)->post(route('app.scheduled-reports.toggle', $s));
        $this->assertFalse($s->fresh()->is_active);

        [, $other] = $this->setUpCompany();
        $this->actingAs($other)->post(route('app.scheduled-reports.send-now', $s))->assertNotFound();
        $this->actingAs($other)->delete(route('app.scheduled-reports.destroy', $s))->assertNotFound();

        $this->actingAs($owner)->get(route('app.scheduled-reports.index'))->assertOk()->assertSee('Scheduled reports');
        $this->actingAs($owner)->delete(route('app.scheduled-reports.destroy', $s));
        $this->assertSame(0, ScheduledReport::count());
    }
}
