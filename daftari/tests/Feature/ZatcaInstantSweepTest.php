<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\ZatcaInvoiceLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ZatcaInstantSweepTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(Company $company, \DateTimeInterface $createdAt): Invoice
    {
        $client = Client::create(['company_id' => $company->id, 'name' => 'Walk-in '.uniqid()]);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'S-'.uniqid(), 'type' => 'simplified', 'status' => 'sent',
            'issue_date' => now()->toDateString(), 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);
        $invoice->forceFill(['created_at' => $createdAt])->save();

        return $invoice;
    }

    public function test_the_sweep_submits_instant_company_documents_the_queue_missed_but_leaves_new_ones(): void
    {
        Http::fake(['*' => Http::response(['reportingStatus' => 'REPORTED'], 200)]);
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true, 'has_zatca_phase2' => true]);
        $company = Company::create([
            'name' => 'Instant Co', 'slug' => 'in-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'vat_number' => '300012345600003',
            'zatca_integration_mode' => Company::ZATCA_MODE_PHASE2, 'zatca_onboarding_status' => 'onboarded', 'zatca_production_csid' => 'csid',
            'zatca_production_secret' => 'secret', 'zatca_sync_frequency' => 'instant', 'zatca_sync_b2c' => true, 'zatca_sync_b2b' => true, 'zatca_environment' => 'production',
        ]);
        Subscription::create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);

        $old = $this->invoice($company, now()->subHour());
        $fresh = $this->invoice($company, now()->subMinutes(2));

        $this->artisan('zatca:sync-invoices', ['--frequency' => 'instant'])->assertSuccessful();

        $this->assertSame(1, ZatcaInvoiceLog::where('invoice_id', $old->id)->count());
        $this->assertSame(0, ZatcaInvoiceLog::where('invoice_id', $fresh->id)->count());
    }

    public function test_hourly_sweep_ignores_instant_companies(): void
    {
        Http::fake();
        $company = Company::create(['name' => 'Instant Co', 'slug' => 'in-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'zatca_integration_mode' => Company::ZATCA_MODE_PHASE2, 'zatca_onboarding_status' => 'onboarded', 'zatca_sync_frequency' => 'instant']);
        $old = $this->invoice($company, now()->subHour());

        $this->artisan('zatca:sync-invoices', ['--frequency' => 'hourly'])->assertSuccessful();

        $this->assertSame(0, ZatcaInvoiceLog::where('invoice_id', $old->id)->count());
    }
}
