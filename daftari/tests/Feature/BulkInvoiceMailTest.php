<?php

namespace Tests\Feature;

use App\Mail\InvoiceMail;
use App\Mail\OverdueInvoiceReminderMail;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BulkInvoiceMailTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(Company $c, Client $cl, string $no, string $status, int $dueDaysFromNow): Invoice
    {
        return Invoice::create(['company_id' => $c->id, 'client_id' => $cl->id, 'invoice_number' => $no, 'issue_date' => now()->subDays(60), 'due_date' => now()->addDays($dueDaysFromNow), 'status' => $status, 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'discount_type' => 'fixed', 'discount_value' => 0]);
    }

    public function test_bulk_email_sends_only_issued_invoices_with_a_client_email_and_reports_the_rest(): void
    {
        Mail::fake();
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $withMail = Client::create(['company_id' => $company->id, 'name' => 'A', 'email' => 'a@example.test']);
        $noMail = Client::create(['company_id' => $company->id, 'name' => 'B']);
        $ok = $this->invoice($company, $withMail, 'OK-1', 'sent', 10);
        $draft = $this->invoice($company, $withMail, 'DR-1', 'draft', 10);
        $nomail = $this->invoice($company, $noMail, 'NM-1', 'sent', 10);

        $r = $this->actingAs($owner)->post(route('app.invoices.bulk-email'), ['ids' => [$ok->id, $draft->id, $nomail->id]]);

        $r->assertSessionHas('status');
        Mail::assertQueued(InvoiceMail::class, 1);
        $status = session('status');
        $this->assertStringContainsString('1 invoice(s) emailed', $status);
        $this->assertStringContainsString('DR-1', $status);
        $this->assertStringContainsString('NM-1', $status);
    }

    public function test_bulk_remind_only_reaches_overdue_invoices_and_records_the_reminder(): void
    {
        Mail::fake();
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'A', 'email' => 'a@example.test']);
        $late = $this->invoice($company, $client, 'LATE-1', 'sent', -20);
        $fresh = $this->invoice($company, $client, 'FRESH-1', 'sent', 10);

        $this->actingAs($owner)->post(route('app.invoices.bulk-remind'), ['ids' => [$late->id, $fresh->id]])->assertSessionHas('status');

        Mail::assertQueued(OverdueInvoiceReminderMail::class, 1);
        $this->assertSame(2, (int) $late->fresh()->last_reminder_tier, '20 days overdue is the 14-day rung');
        $this->assertNotNull($late->fresh()->last_reminder_sent_at);
        $this->assertNull($fresh->fresh()->last_reminder_sent_at);
        $this->assertStringContainsString('FRESH-1', session('status'));
    }

    public function test_other_companies_invoices_are_never_mailed_and_the_list_shows_the_buttons(): void
    {
        Mail::fake();
        $a = Company::create(['name' => 'A', 'slug' => 'a-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $b = Company::create(['name' => 'B', 'slug' => 'b-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $ownerA = User::factory()->create(['role' => 'owner', 'company_id' => $a->id, 'status' => 'active']);
        $clientB = Client::create(['company_id' => $b->id, 'name' => 'X', 'email' => 'x@example.test']);
        $theirs = $this->invoice($b, $clientB, 'B-1', 'sent', -30);

        $this->actingAs($ownerA)->post(route('app.invoices.bulk-email'), ['ids' => [$theirs->id]]);
        $this->actingAs($ownerA)->post(route('app.invoices.bulk-remind'), ['ids' => [$theirs->id]]);
        Mail::assertNothingQueued();
        Mail::assertNothingSent();

        $clientA = Client::create(['company_id' => $a->id, 'name' => 'Y']);
        $this->invoice($a, $clientA, 'A-1', 'sent', 5);
        $this->actingAs($ownerA)->get(route('app.invoices.index'))->assertOk()->assertSee('Email selected')->assertSee('Send payment reminder');
    }
}
