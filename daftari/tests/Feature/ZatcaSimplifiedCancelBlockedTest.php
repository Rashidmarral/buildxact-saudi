<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZatcaSimplifiedCancelBlockedTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(bool $b2c = true): array
    {
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true, 'has_zatca_phase2' => true]);
        $company = Company::create([
            'name' => 'Shop Co', 'slug' => 'sh-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'vat_number' => '300012345600003',
            'zatca_integration_mode' => Company::ZATCA_MODE_PHASE2, 'zatca_onboarding_status' => 'onboarded', 'zatca_production_csid' => 'csid',
            'zatca_sync_b2c' => $b2c, 'zatca_sync_b2b' => true,
        ]);
        Subscription::create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Walk-in']);

        return [$company, $owner, $client];
    }

    private function invoice(Company $company, Client $client, string $type): Invoice
    {
        return Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'I-'.uniqid(), 'type' => $type, 'status' => 'sent',
            'issue_date' => now()->toDateString(), 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);
    }

    public function test_an_unreported_simplified_invoice_cannot_be_cancelled_in_phase_2(): void
    {
        [$company, $owner, $client] = $this->setUpCompany();
        $invoice = $this->invoice($company, $client, 'simplified');

        $this->actingAs($owner)->post(route('app.invoices.cancel', $invoice))->assertSessionHasErrors('invoice');
        $this->assertSame('sent', $invoice->fresh()->status);
    }

    public function test_a_standard_invoice_that_was_never_cleared_can_still_be_cancelled(): void
    {
        [$company, $owner, $client] = $this->setUpCompany();
        $invoice = $this->invoice($company, $client, 'standard');

        $this->actingAs($owner)->post(route('app.invoices.cancel', $invoice))->assertSessionDoesntHaveErrors();
        $this->assertSame('cancelled', $invoice->fresh()->status);
    }

    public function test_a_simplified_invoice_can_be_cancelled_when_b2c_reporting_is_off(): void
    {
        [$company, $owner, $client] = $this->setUpCompany(false);
        $invoice = $this->invoice($company, $client, 'simplified');

        $this->actingAs($owner)->post(route('app.invoices.cancel', $invoice))->assertSessionDoesntHaveErrors();
        $this->assertSame('cancelled', $invoice->fresh()->status);
    }
}
