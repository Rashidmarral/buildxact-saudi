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
 * partyRows() (behind Reports > Customers/Suppliers) and
 * agedReceivablesRows()/agedPayablesRows()/the detail variants (behind
 * Reports > Aging and Aging Details) all grouped documents by party id
 * alone, with no currency check — a party billed in more than one
 * currency previously got one row/bucket blending both currencies'
 * raw totals into a meaningless number, and the report-wide grand
 * totals blended every party's already-blended number again. Both
 * reports now scope to the company's own base currency, same as
 * receivablesPayablesByContact() already does.
 */
class PartyReportsMultiCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Multi Currency Co.', 'slug' => 'mcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function makeInvoice(Company $company, Client $client, string $number, float $total, string $currency): Invoice
    {
        return Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => $number,
            'status' => 'sent', 'issue_date' => now()->subDays(5), 'due_date' => now()->addDays(30),
            'currency' => $currency, 'exchange_rate' => 1, 'subtotal' => $total, 'vat_total' => 0, 'total' => $total,
        ]);
    }

    private function makeBill(Company $company, Supplier $supplier, string $number, float $total, string $currency): Bill
    {
        return Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => $number,
            'status' => 'posted', 'bill_date' => now()->subDays(5), 'due_date' => now()->addDays(30),
            'currency' => $currency, 'exchange_rate' => 1, 'subtotal' => $total, 'vat_total' => 0, 'total' => $total,
        ]);
    }

    public function test_customer_report_only_counts_base_currency_invoices_for_a_multi_currency_client(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);
        $this->makeInvoice($company, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($company, $client, 'INV-USD-1', 500, 'USD');

        $response = $this->actingAs($owner)->get(route('app.reports.customers'));

        $response->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(1000.0, $rows->first()['invoiced']);
        $this->assertSame(1000.0, $rows->first()['outstanding']);
    }

    public function test_supplier_report_only_counts_base_currency_bills_for_a_multi_currency_supplier(): void
    {
        [$company, $owner] = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Multi Currency Supplier']);
        $this->makeBill($company, $supplier, 'BILL-SAR-1', 2000, 'SAR');
        $this->makeBill($company, $supplier, 'BILL-EUR-1', 300, 'EUR');

        $response = $this->actingAs($owner)->get(route('app.reports.suppliers'));

        $response->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(2000.0, $rows->first()['invoiced']);
    }

    public function test_aging_report_only_buckets_base_currency_invoices_for_a_multi_currency_client(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);
        $this->makeInvoice($company, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($company, $client, 'INV-USD-1', 500, 'USD');

        $response = $this->actingAs($owner)->get(route('app.reports.aging', ['type' => 'receivables']));

        $response->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(1000.0, $rows->first()['total']);
    }

    public function test_aging_details_report_only_lists_base_currency_bills_for_a_multi_currency_supplier(): void
    {
        [$company, $owner] = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Multi Currency Supplier']);
        $this->makeBill($company, $supplier, 'BILL-SAR-1', 2000, 'SAR');
        $this->makeBill($company, $supplier, 'BILL-EUR-1', 300, 'EUR');

        $response = $this->actingAs($owner)->get(route('app.reports.aging-details', ['type' => 'payables']));

        $response->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        $this->assertSame('BILL-SAR-1', $rows->first()['reference']);
        $this->assertSame(2000.0, $response->viewData('totalDue'));
    }
}
