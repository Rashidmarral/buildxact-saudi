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
 * totals blended every party's already-blended number again. The
 * Customers/Suppliers reports scope to the company's own base currency,
 * same as receivablesPayablesByContact() does. The aging reports instead
 * include foreign-currency documents, each converted to the base
 * currency at its own booking rate, so their totals agree with the
 * receivable/payable control accounts (see AgingForeignCurrencyTest).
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

    private function makeInvoice(Company $company, Client $client, string $number, float $total, string $currency, float $rate = 1): Invoice
    {
        return Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => $number,
            'status' => 'sent', 'issue_date' => now()->subDays(5), 'due_date' => now()->addDays(30),
            'currency' => $currency, 'exchange_rate' => $rate, 'subtotal' => $total, 'vat_total' => 0, 'total' => $total,
        ]);
    }

    private function makeBill(Company $company, Supplier $supplier, string $number, float $total, string $currency, float $rate = 1): Bill
    {
        return Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => $number,
            'status' => 'posted', 'bill_date' => now()->subDays(5), 'due_date' => now()->addDays(30),
            'currency' => $currency, 'exchange_rate' => $rate, 'subtotal' => $total, 'vat_total' => 0, 'total' => $total,
        ]);
    }

    public function test_customer_report_converts_foreign_invoices_for_a_multi_currency_client(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);
        $this->makeInvoice($company, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($company, $client, 'INV-USD-1', 500, 'USD', 3.75);

        $response = $this->actingAs($owner)->get(route('app.reports.customers'));

        $response->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        // 1000 SAR + 500 USD booked at 3.75 = 2875 SAR.
        $this->assertSame(2875.0, $rows->first()['invoiced']);
        $this->assertSame(2875.0, $rows->first()['outstanding']);
        $this->assertSame(1, $rows->first()['foreignCount']);
        $this->assertSame(1, $response->viewData('foreignCount'));
        $response->assertSee('Includes 1 foreign-currency documents converted to SAR at their booking rate.');
    }

    public function test_supplier_report_converts_foreign_bills_for_a_multi_currency_supplier(): void
    {
        [$company, $owner] = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Multi Currency Supplier']);
        $this->makeBill($company, $supplier, 'BILL-SAR-1', 2000, 'SAR');
        $this->makeBill($company, $supplier, 'BILL-EUR-1', 300, 'EUR', 4.0);

        $response = $this->actingAs($owner)->get(route('app.reports.suppliers'));

        $response->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(3200.0, $rows->first()['invoiced']);
        $this->assertSame(3200.0, $rows->first()['outstanding']);
    }

    public function test_aging_report_converts_foreign_invoices_for_a_multi_currency_client(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);
        $this->makeInvoice($company, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($company, $client, 'INV-USD-1', 500, 'USD', 3.75);

        $response = $this->actingAs($owner)->get(route('app.reports.aging', ['type' => 'receivables']));

        $response->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(1, $rows);
        // 1000 SAR + 500 USD booked at 3.75 = 2875 SAR, one party row.
        $this->assertSame(2875.0, $rows->first()['total']);
        $this->assertSame(1, $rows->first()['foreignCount']);
    }

    public function test_aging_details_report_lists_foreign_bills_converted_for_a_multi_currency_supplier(): void
    {
        [$company, $owner] = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Multi Currency Supplier']);
        $this->makeBill($company, $supplier, 'BILL-SAR-1', 2000, 'SAR');
        $this->makeBill($company, $supplier, 'BILL-EUR-1', 300, 'EUR', 4.0);

        $response = $this->actingAs($owner)->get(route('app.reports.aging-details', ['type' => 'payables']));

        $response->assertOk();
        $rows = $response->viewData('rows');
        $this->assertCount(2, $rows);
        $eur = $rows->firstWhere('reference', 'BILL-EUR-1');
        $this->assertSame(1200.0, $eur['due']);
        $this->assertSame(300.0, $eur['originalDue']);
        $this->assertSame('EUR', $eur['currency']);
        $this->assertSame(3200.0, $response->viewData('totalDue'));
    }

    public function test_customer_report_converts_a_foreign_payment_at_its_own_rate(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);
        $invoice = $this->makeInvoice($company, $client, 'INV-USD-1', 500, 'USD', 3.75);
        \App\Models\InvoicePayment::create(['invoice_id' => $invoice->id, 'amount' => 100, 'exchange_rate' => 3.80, 'paid_at' => now()->toDateString(), 'method' => 'bank']);
        $invoice->update(['amount_paid' => 100]);

        $row = $this->actingAs($owner)->get(route('app.reports.customers'))->viewData('rows')->first();

        $this->assertSame(380.0, $row['received']);          // 100 USD paid at 3.80
        $this->assertSame(1500.0, $row['outstanding']);      // 400 USD still open at 3.75
    }

    public function test_customer_and_supplier_exports_render_with_foreign_documents(): void
    {
        [$company, $owner] = $this->makeOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'S']);
        $this->makeInvoice($company, $client, 'INV-USD-1', 500, 'USD', 3.75);
        $this->makeBill($company, $supplier, 'BILL-EUR-1', 300, 'EUR', 4.0);

        foreach (['customers', 'suppliers'] as $report) {
            foreach (['csv', 'excel', 'pdf'] as $export) {
                $this->actingAs($owner)->get(route('app.reports.'.$report, ['export' => $export]))->assertOk();
            }
        }
    }

    public function test_other_companies_foreign_documents_never_appear_in_the_customer_report(): void
    {
        [$company, $owner] = $this->makeOwner();
        [$other] = $this->makeOwner();
        $theirs = Client::create(['company_id' => $other->id, 'name' => 'Theirs']);
        $this->makeInvoice($other, $theirs, 'INV-X', 999, 'USD', 3.75);

        $this->assertCount(0, $this->actingAs($owner)->get(route('app.reports.customers'))->viewData('rows'));
    }
}
