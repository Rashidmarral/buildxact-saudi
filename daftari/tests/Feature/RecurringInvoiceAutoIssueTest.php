<?php

namespace Tests\Feature;

use App\Mail\InvoiceMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use App\Models\TaxRate;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RecurringInvoiceAutoIssueTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function world(array $companyOverrides = [], array $scheduleOverrides = [], array $clientOverrides = []): array
    {
        Carbon::setTestNow('2027-03-10');
        $company = Company::create(['name' => 'RI Co', 'slug' => 'ri-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $company->forceFill($companyOverrides)->save();
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(array_merge(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Rent Client', 'email' => 'rent@example.com'], $clientOverrides));

        $schedule = RecurringInvoice::create(array_merge([
            'company_id' => $company->id, 'client_id' => $client->id, 'created_by' => $owner->id, 'title' => 'Monthly rent',
            'type' => 'standard', 'frequency' => 'monthly', 'due_days' => 30,
            'start_date' => '2027-03-10', 'next_run_date' => '2027-03-10',
        ], $scheduleOverrides));
        RecurringInvoiceItem::create(['recurring_invoice_id' => $schedule->id, 'description' => 'Rent', 'quantity' => 1, 'unit_price' => 1000, 'vat_rate' => 15, 'sort_order' => 0]);

        return [$company, $owner, $client, $schedule];
    }

    public function test_default_schedules_still_create_only_a_draft(): void
    {
        Mail::fake();
        [$company, $owner, $client, $schedule] = $this->world();

        $this->artisan('invoices:generate-recurring')->assertSuccessful();

        $invoice = Invoice::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->count());
        Mail::assertNothingQueued();
        Mail::assertNothingSent();
    }

    public function test_an_opted_in_schedule_issues_posts_and_emails(): void
    {
        Mail::fake();
        [$company, $owner, $client, $schedule] = $this->world([], ['auto_issue' => true, 'auto_email' => true]);

        $this->artisan('invoices:generate-recurring')->assertSuccessful();

        $invoice = Invoice::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
        $this->assertSame('sent', $invoice->status);
        $this->assertGreaterThan(0, JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->count());
        Mail::assertQueued(InvoiceMail::class, fn ($m) => $m->hasTo('rent@example.com'));
        $this->assertNull($schedule->fresh()->last_auto_issue_note);
        $this->assertSame('2027-04-10', $schedule->fresh()->next_run_date->toDateString());
    }

    public function test_issue_without_email_when_only_auto_issue_is_on(): void
    {
        Mail::fake();
        [$company, , , $schedule] = $this->world([], ['auto_issue' => true]);

        $this->artisan('invoices:generate-recurring')->assertSuccessful();

        $this->assertSame('sent', Invoice::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail()->status);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_client_without_email_is_issued_but_not_mailed_and_the_creator_is_told(): void
    {
        Mail::fake();
        Notification::fake();
        [$company, $owner, , $schedule] = $this->world([], ['auto_issue' => true, 'auto_email' => true], ['email' => null]);

        $this->artisan('invoices:generate-recurring')->assertSuccessful();

        $this->assertSame('sent', Invoice::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail()->status);
        Mail::assertNothingSent();
        Notification::assertSentTo($owner, GenericNotification::class);
        $this->assertStringContainsString('no email', (string) $schedule->fresh()->last_auto_issue_note);
    }

    public function test_an_invoice_that_needs_approval_stays_a_draft_and_nothing_posts(): void
    {
        Mail::fake();
        Notification::fake();
        [$company, $owner, , $schedule] = $this->world(['invoice_approval_threshold' => 500], ['auto_issue' => true, 'auto_email' => true]);

        $this->artisan('invoices:generate-recurring')->assertSuccessful();

        $invoice = Invoice::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->count());
        Mail::assertNothingSent();
        Notification::assertSentTo($owner, GenericNotification::class);
        $this->assertStringContainsString('approval', (string) $schedule->fresh()->last_auto_issue_note);
    }

    public function test_credit_hold_and_a_locked_period_leave_a_draft(): void
    {
        Mail::fake();
        Notification::fake();
        [$company, $owner, $client, $schedule] = $this->world([], ['auto_issue' => true], ['credit_hold' => true, 'credit_hold_reason' => 'Overdue']);
        $this->artisan('invoices:generate-recurring')->assertSuccessful();
        $this->assertSame('draft', Invoice::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail()->status);

        // Locked period: release the hold, lock the books through the next run date.
        $client->update(['credit_hold' => false]);
        $company->forceFill(['accounting_lock_date' => '2027-04-30'])->save();
        Carbon::setTestNow('2027-04-10');
        $this->artisan('invoices:generate-recurring')->assertSuccessful();

        $second = Invoice::withoutGlobalScopes()->where('company_id', $company->id)->orderByDesc('id')->first();
        $this->assertSame('draft', $second->status);
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertStringContainsString('locked', (string) $schedule->fresh()->last_auto_issue_note);
    }

    public function test_the_form_saves_the_flags_and_email_needs_issue(): void
    {
        [$company, $owner, $client, $schedule] = $this->world();
        $this->actingAs($owner);

        $payload = [
            'title' => 'Rent', 'client_id' => $client->id, 'type' => 'standard', 'frequency' => 'monthly', 'due_days' => 30,
            'start_date' => '2027-03-10', 'auto_issue' => '0', 'auto_email' => '1',
            'items' => [['description' => 'Rent', 'quantity' => 1, 'unit_price' => 1000, 'vat_rate' => 15]],
        ];
        $this->post(route('app.recurring-invoices.store'), $payload)->assertSessionHasNoErrors();
        $off = RecurringInvoice::where('title', 'Rent')->firstOrFail();
        $this->assertFalse($off->auto_issue);
        $this->assertFalse($off->auto_email);    // email alone is ignored

        $this->post(route('app.recurring-invoices.store'), array_merge($payload, ['title' => 'Rent 2', 'auto_issue' => '1']))->assertSessionHasNoErrors();
        $on = RecurringInvoice::where('title', 'Rent 2')->firstOrFail();
        $this->assertTrue($on->auto_issue);
        $this->assertTrue($on->auto_email);
        $this->get(route('app.recurring-invoices.edit', $on))->assertOk()->assertSee('Automatic issuing');
    }
}
