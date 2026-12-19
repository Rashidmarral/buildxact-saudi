<?php

namespace Tests\Feature;

use App\Mail\UpcomingInvoiceReminderMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class UpcomingDueReminderTest extends TestCase
{
    use RefreshDatabase;

    private function setup2(bool $enabled = true, int $days = 3): Company
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR',
            'due_reminder_enabled' => $enabled, 'due_reminder_days' => $days]);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);

        return $c;
    }

    private function invoice(Company $c, string $due, array $o = []): Invoice
    {
        $client = Client::create(['company_id' => $c->id, 'name' => 'Cl '.uniqid(), 'email' => array_key_exists('email', $o) ? $o['email'] : 'a@example.com']);

        return Invoice::withoutGlobalScopes()->create(array_merge([
            'company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'issue_date' => now()->subDays(20)->toDateString(), 'due_date' => $due,
            'status' => 'sent', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ], array_diff_key($o, ['email' => 1])));
    }

    public function test_off_by_default_sends_nothing(): void
    {
        Mail::fake();
        $c = $this->setup2(false);
        $this->invoice($c, now()->addDays(2)->toDateString());

        $this->artisan('invoices:send-due-reminders')->assertSuccessful();
        Mail::assertNothingQueued();
        Mail::assertNothingSent();
    }

    public function test_sends_once_within_window(): void
    {
        Mail::fake();
        $c = $this->setup2(true, 3);
        $inv = $this->invoice($c, now()->addDays(2)->toDateString());

        $this->artisan('invoices:send-due-reminders')->assertSuccessful();
        $this->artisan('invoices:send-due-reminders')->assertSuccessful();

        Mail::assertQueued(UpcomingInvoiceReminderMail::class, 1);
        $this->assertNotNull($inv->fresh()->due_reminder_sent_at);
    }

    public function test_skips_outside_window_overdue_disputed_paid_and_no_email(): void
    {
        Mail::fake();
        $c = $this->setup2(true, 3);
        $this->invoice($c, now()->addDays(10)->toDateString());                       // too far
        $this->invoice($c, now()->subDay()->toDateString());                          // overdue
        $this->invoice($c, now()->addDay()->toDateString(), ['disputed_at' => now()]); // disputed
        $this->invoice($c, now()->addDay()->toDateString(), ['status' => 'paid']);     // paid
        $this->invoice($c, now()->addDay()->toDateString(), ['email' => null]);        // no email

        $this->artisan('invoices:send-due-reminders')->assertSuccessful();
        Mail::assertNothingQueued();
    }

    public function test_due_today_is_included(): void
    {
        Mail::fake();
        $c = $this->setup2(true, 1);
        $this->invoice($c, now()->toDateString());

        $this->artisan('invoices:send-due-reminders')->assertSuccessful();
        Mail::assertQueued(UpcomingInvoiceReminderMail::class, 1);
    }

    public function test_mail_renders(): void
    {
        $c = $this->setup2();
        $inv = $this->invoice($c, now()->addDays(2)->toDateString());
        $html = (new UpcomingInvoiceReminderMail($inv->load('client', 'company')))->render();
        $this->assertStringContainsString($inv->invoice_number, $html);
    }
}
