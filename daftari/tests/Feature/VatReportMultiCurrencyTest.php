<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VatReturnPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The VAT/Tax report (and the persisted VAT Return filing figures) used
 * to sum Invoice/Bill subtotal/vat_total directly — those are stored in
 * each document's own currency, so a foreign-currency invoice or bill
 * silently blended its raw numbers into this SAR tax filing. Both now
 * convert through Invoice::baseCurrencyVatTotal()/baseCurrencySubtotal()
 * and Bill's equivalents, the same conversion LedgerPostingService
 * already applies before anything reaches a journal line.
 */
class VatReportMultiCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyWithAccess(): Company
    {
        $company = Company::create(['name' => 'Vat Fx Co.', 'slug' => 'vat-fx-'.uniqid(), 'currency' => 'SAR']);
        $plan = Plan::create([
            'name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000,
            'is_active' => true, 'has_vat_return_report' => true,
        ]);
        Subscription::create([
            'company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(),
        ]);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_the_vat_report_converts_a_foreign_currency_invoice_to_base_currency_before_summing_output_tax(): void
    {
        $company = $this->makeCompanyWithAccess();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);

        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-SAR-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'SAR', 'exchange_rate' => 1,
            'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150,
        ]);
        // A USD invoice at 3.75 SAR/USD — raw vat_total is 15, base
        // currency value is 15 * 3.75 = 56.25.
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);

        $response = $this->actingAs($owner)->get(route('app.reports.vat', ['period' => 'this_month']));

        $response->assertOk();
        $response->assertViewHas('outputTaxFromInvoices', fn ($value) => abs($value - 206.25) < 0.01);
        $response->assertViewHas('netSalesExclTax', fn ($value) => abs($value - 1375.0) < 0.01);
    }

    public function test_the_vat_report_converts_a_foreign_currency_bill_to_base_currency_before_summing_input_tax(): void
    {
        $company = $this->makeCompanyWithAccess();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);

        Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-SAR-1',
            'status' => 'posted', 'bill_date' => now(), 'currency' => 'SAR', 'exchange_rate' => 1,
            'subtotal' => 2000, 'vat_total' => 300, 'total' => 2300,
        ]);
        // A EUR bill at 4.0 SAR/EUR — raw vat_total is 30, base currency
        // value is 30 * 4.0 = 120.
        Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-EUR-1',
            'status' => 'posted', 'bill_date' => now(), 'currency' => 'EUR', 'exchange_rate' => 4.0,
            'subtotal' => 200, 'vat_total' => 30, 'total' => 230,
        ]);

        $response = $this->actingAs($owner)->get(route('app.reports.vat', ['period' => 'this_month', 'tab' => 'purchases']));

        $response->assertOk();
        $response->assertViewHas('inputTaxPurchases', fn ($value) => abs($value - 420.0) < 0.01);
        $response->assertViewHas('netPurchasesExclTax', fn ($value) => abs($value - 2800.0) < 0.01);
    }

    public function test_recording_a_vat_return_period_converts_foreign_currency_documents_to_base_currency(): void
    {
        $company = $this->makeCompanyWithAccess();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);

        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.store'), [
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'credit_brought_forward' => 0,
        ])->assertSessionDoesntHaveErrors();

        $period = VatReturnPeriod::latest('id')->first();
        $this->assertNotNull($period);
        $this->assertEqualsWithDelta(56.25, (float) $period->output_tax, 0.01);
    }
}
