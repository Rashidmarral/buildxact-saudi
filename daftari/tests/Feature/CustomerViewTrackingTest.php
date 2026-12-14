<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerViewTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function sentInvoice(): array
    {
        $company = Company::create(['name' => 'V Co.', 'slug' => 'v-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'zatca_integration_mode' => 'disabled']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'I-1', 'issue_date' => now(), 'due_date' => now()->addDays(30), 'status' => 'sent', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'discount_type' => 'fixed', 'discount_value' => 0]);

        return [$owner, $invoice->fresh()];
    }

    private function open(Invoice $invoice, string $agent = 'Mozilla/5.0 (iPhone) Safari')
    {
        return $this->withHeader('User-Agent', $agent)->get(route('public.invoices.show', [$invoice->id, $invoice->public_token]));
    }

    public function test_a_real_visit_is_counted_and_shown_to_staff(): void
    {
        [$owner, $invoice] = $this->sentInvoice();
        $this->open($invoice)->assertOk();
        $this->open($invoice)->assertOk();

        $fresh = $invoice->fresh();
        $this->assertSame(2, $fresh->view_count);
        $this->assertNotNull($fresh->first_viewed_at);

        $this->actingAs($owner)->get(route('app.invoices.show', $fresh))->assertOk()->assertSee('Viewed by customer');
    }

    public function test_bots_and_signed_in_staff_do_not_count(): void
    {
        [$owner, $invoice] = $this->sentInvoice();
        $this->open($invoice, 'WhatsApp/2.23 A');
        $this->open($invoice, 'Slackbot-LinkExpanding 1.0');
        $this->assertSame(0, $invoice->fresh()->view_count);

        $this->actingAs($owner)->withHeader('User-Agent', 'Mozilla/5.0 Safari')->get(route('public.invoices.show', [$invoice->id, $invoice->public_token]))->assertOk();
        $this->assertSame(0, $invoice->fresh()->view_count);

        $this->actingAs($owner)->get(route('app.invoices.show', $invoice->fresh()))->assertOk()->assertSee('Not opened yet');
    }
}
