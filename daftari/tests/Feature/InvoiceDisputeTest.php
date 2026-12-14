<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InvoiceDisputeTest extends TestCase
{
    use RefreshDatabase;

    private function overdueInvoice(array $companyExtra = []): array
    {
        $company = Company::create(['name' => 'D Co.', 'slug' => 'd-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'zatca_integration_mode' => 'disabled'] + $companyExtra);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C', 'email' => 'c@example.test']);
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'I-1', 'issue_date' => now()->subDays(60), 'due_date' => now()->subDays(40), 'status' => 'sent', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'discount_type' => 'fixed', 'discount_value' => 0]);

        return [$owner, $invoice->fresh()];
    }

    public function test_marking_and_resolving_a_dispute(): void
    {
        [$owner, $invoice] = $this->overdueInvoice();

        $this->actingAs($owner)->post(route('app.invoices.dispute', $invoice), [])->assertSessionHasErrors('reason');
        $this->post(route('app.invoices.dispute', $invoice), ['reason' => 'Goods damaged'])->assertSessionHasNoErrors();

        $fresh = $invoice->fresh();
        $this->assertNotNull($fresh->disputed_at);
        $this->assertSame('Goods damaged', $fresh->dispute_reason);
        $this->get(route('app.invoices.show', $fresh))->assertOk()->assertSee('Goods damaged')->assertSee('Resolve dispute');
        $this->get(route('app.invoices.index'))->assertOk()->assertSee('Disputed');

        $this->post(route('app.invoices.resolve-dispute', $fresh));
        $this->assertNull($invoice->fresh()->disputed_at);
    }

    public function test_cannot_dispute_a_draft_or_a_paid_invoice(): void
    {
        [$owner, $invoice] = $this->overdueInvoice();
        $invoice->update(['status' => 'draft']);
        $this->actingAs($owner)->post(route('app.invoices.dispute', $invoice), ['reason' => 'x'])->assertSessionHasErrors('invoice');

        $invoice->update(['status' => 'sent', 'amount_paid' => 115]);
        $this->post(route('app.invoices.dispute', $invoice), ['reason' => 'x'])->assertSessionHasErrors('invoice');
    }

    public function test_disputed_invoices_get_no_reminders_or_late_fees(): void
    {
        Mail::fake();
        [$owner, $invoice] = $this->overdueInvoice(['late_fee_enabled' => true, 'late_fee_type' => 'percent', 'late_fee_value' => 5, 'late_fee_grace_days' => 0]);
        $this->actingAs($owner)->post(route('app.invoices.dispute', $invoice), ['reason' => 'Wrong price']);

        $this->artisan('invoices:send-overdue-reminders')->assertSuccessful();
        $this->artisan('invoices:apply-late-fees')->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertNull($invoice->fresh()->last_reminder_sent_at);
        $this->assertSame(1, Invoice::count()); // no fee invoice raised

        $this->post(route('app.invoices.resolve-dispute', $invoice));
        $this->artisan('invoices:apply-late-fees')->assertSuccessful();
        $this->assertSame(2, Invoice::count());
    }

    public function test_bulk_remind_skips_disputed(): void
    {
        Mail::fake();
        [$owner, $invoice] = $this->overdueInvoice();
        $this->actingAs($owner)->post(route('app.invoices.dispute', $invoice), ['reason' => 'Wrong price']);
        $this->post(route('app.invoices.bulk-remind'), ['ids' => [$invoice->id]])->assertSessionHas('status', fn ($m) => str_contains($m, '0 reminder') && str_contains($m, 'disputed'));
        Mail::assertNothingQueued();
    }
}
