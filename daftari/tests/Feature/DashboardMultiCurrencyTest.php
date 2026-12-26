<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * DashboardController's home-screen stat cards and chart series summed
 * Invoice/Bill/InvoicePayment amounts across the whole company with no
 * currency check — the same bug class fixed repeatedly this session
 * elsewhere (Sales Report, Customer/Supplier Balance Summary, Aging,
 * VAT). A foreign-currency invoice or bill would otherwise blend its
 * raw numbers into these totals. Each foreign document now converts to
 * the company's base currency at its own booking rate, so the figures are
 * one currency and agree with the reports.
 */
class DashboardMultiCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Dashboard Fx Co.', 'slug' => 'dashboard-fx-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_total_invoiced_stat_converts_foreign_invoices_at_their_booking_rate(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);

        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-SAR-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'SAR', 'exchange_rate' => 1,
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000,
        ]);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 500, 'vat_total' => 0, 'total' => 500,
        ]);

        $response = $this->actingAs($owner)->get(route('app.dashboard'));

        $response->assertOk();
        $response->assertViewHas('stats', fn ($stats) => abs($stats['total_invoiced'] - 2875.0) < 0.01);
        // A count has no currency to convert, so both invoices still count.
        $response->assertViewHas('stats', fn ($stats) => $stats['invoice_count'] === 2);
    }

    public function test_total_purchases_this_month_stat_converts_foreign_bills(): void
    {
        [$company, $owner] = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Multi Currency Supplier']);

        Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-SAR-1',
            'status' => 'posted', 'bill_date' => now(), 'currency' => 'SAR', 'exchange_rate' => 1,
            'subtotal' => 2000, 'vat_total' => 0, 'total' => 2000,
        ]);
        Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-EUR-1',
            'status' => 'posted', 'bill_date' => now(), 'currency' => 'EUR', 'exchange_rate' => 4,
            'subtotal' => 300, 'vat_total' => 0, 'total' => 300,
        ]);

        $response = $this->actingAs($owner)->get(route('app.dashboard'));

        $response->assertOk();
        $response->assertViewHas('stats', fn ($stats) => abs($stats['total_purchases_this_month'] - 3200.0) < 0.01);
    }

    public function test_sales_purchases_chart_converts_foreign_documents(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);

        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-SAR-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'SAR', 'exchange_rate' => 1,
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000,
        ]);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 500, 'vat_total' => 0, 'total' => 500,
        ]);

        $response = $this->actingAs($owner)->get(route('app.dashboard'));

        $response->assertOk();
        $response->assertViewHas('charts', fn ($charts) => abs(array_sum($charts['salesPurchases']['sales']) - 2875.0) < 0.01);
    }

    public function test_top_customers_chart_converts_foreign_invoices(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);

        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-SAR-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'SAR', 'exchange_rate' => 1,
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000,
        ]);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 500, 'vat_total' => 0, 'total' => 500,
        ]);

        $response = $this->actingAs($owner)->get(route('app.dashboard'));

        $response->assertOk();
        $response->assertViewHas('charts', fn ($charts) => abs($charts['topCustomers']->first()['total'] - 2875.0) < 0.01);
    }
}
