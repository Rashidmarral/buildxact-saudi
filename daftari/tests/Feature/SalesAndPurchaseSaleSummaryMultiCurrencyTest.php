<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * sales() summed every invoice line's total/VAT across the whole
 * company into one figure, and purchaseSaleSummary() summed Invoice/
 * Bill totals per month the same way — both with no currency check, the
 * same bug class fixed repeatedly this session elsewhere. Both now
 * scope to the company's own base currency.
 */
class SalesAndPurchaseSaleSummaryMultiCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create(['name' => 'Multi Currency Co.', 'slug' => 'mcc-'.uniqid()]);
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeInvoiceWithItem(Company $company, Client $client, string $number, float $total, string $currency): Invoice
    {
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => $number,
            'status' => 'sent', 'issue_date' => now(), 'currency' => $currency, 'exchange_rate' => 1,
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total,
        ]);
        $invoice->items()->create(['description' => 'Line', 'quantity' => 1, 'unit_price' => $total, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => $total]);

        return $invoice;
    }

    public function test_sales_report_only_totals_base_currency_invoices(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);
        $this->makeInvoiceWithItem($company, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoiceWithItem($company, $client, 'INV-USD-1', 500, 'USD');

        $response = $this->actingAs($owner)->get(route('app.reports.sales'));

        $response->assertOk();
        $response->assertViewHas('totalSales', 1000.0);
        $response->assertViewHas('invoiceCount', 1);
    }

    public function test_purchase_sale_summary_only_totals_base_currency_documents(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);

        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-SAR-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'SAR', 'exchange_rate' => 1,
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000,
        ]);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-1',
            'status' => 'sent', 'issue_date' => now(), 'currency' => 'USD', 'exchange_rate' => 1,
            'subtotal' => 500, 'vat_total' => 0, 'total' => 500,
        ]);
        Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-SAR-1',
            'status' => 'posted', 'bill_date' => now(), 'currency' => 'SAR', 'exchange_rate' => 1,
            'subtotal' => 400, 'vat_total' => 0, 'total' => 400,
        ]);
        Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-EUR-1',
            'status' => 'posted', 'bill_date' => now(), 'currency' => 'EUR', 'exchange_rate' => 1,
            'subtotal' => 300, 'vat_total' => 0, 'total' => 300,
        ]);

        $response = $this->actingAs($owner)->get(route('app.reports.purchase-sale-summary'));

        $response->assertOk();
        $response->assertViewHas('salesTotal', 1000.0);
        $response->assertViewHas('purchasesTotal', 400.0);
    }
}
