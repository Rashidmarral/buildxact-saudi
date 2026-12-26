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
 * customerStatementLines()/supplierStatementLines() folded every
 * invoice/bill/payment total straight into one running balance with no
 * currency check — a customer or supplier with documents in more than
 * one currency got a statement whose opening/closing balance and every
 * running total was a meaningless sum of two different currencies' raw
 * numbers (the same bug class just fixed on Client Statement). Now
 * builds for exactly one currency at a time.
 */
class AccountStatementMultiCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Multi Currency Co.', 'slug' => 'mcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeInvoice(User $owner, Client $client, string $number, float $total, string $currency): Invoice
    {
        return Invoice::create([
            'company_id' => $owner->company_id, 'client_id' => $client->id, 'invoice_number' => $number,
            'status' => 'sent', 'issue_date' => now()->subDays(5), 'due_date' => now()->addDays(30),
            'currency' => $currency, 'exchange_rate' => 1, 'subtotal' => $total, 'vat_total' => 0, 'total' => $total,
        ]);
    }

    private function makeBill(User $owner, Supplier $supplier, string $number, float $total, string $currency): Bill
    {
        return Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'bill_number' => $number,
            'status' => 'posted', 'bill_date' => now()->subDays(5), 'due_date' => now()->addDays(30),
            'currency' => $currency, 'exchange_rate' => 1, 'subtotal' => $total, 'vat_total' => 0, 'total' => $total,
        ]);
    }

    public function test_a_single_currency_customer_statement_is_unaffected(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Single Currency Client']);
        $this->makeInvoice($owner, $client, 'INV-1', 1000, 'SAR');

        $response = $this->actingAs($owner)->get(route('app.reports.account-statement', ['type' => 'customer', 'client_id' => $client->id]));

        $response->assertOk();
        $response->assertViewHas('currency', 'SAR');
        $response->assertViewHas('totalInvoiced', 1000.0);
    }

    public function test_a_multi_currency_customer_statement_only_totals_the_selected_currency(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Multi Currency Client']);
        $this->makeInvoice($owner, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($owner, $client, 'INV-USD-1', 500, 'USD');

        $defaultResponse = $this->actingAs($owner)->get(route('app.reports.account-statement', ['type' => 'customer', 'client_id' => $client->id]));
        $defaultResponse->assertOk();
        $defaultResponse->assertViewHas('currency', 'SAR');
        $defaultResponse->assertViewHas('totalInvoiced', 1000.0);
        $defaultResponse->assertViewHas('currencies', ['SAR', 'USD']);

        $usdResponse = $this->actingAs($owner)->get(route('app.reports.account-statement', ['type' => 'customer', 'client_id' => $client->id, 'currency' => 'USD']));
        $usdResponse->assertOk();
        $usdResponse->assertViewHas('currency', 'USD');
        $usdResponse->assertViewHas('totalInvoiced', 500.0);
    }

    public function test_a_multi_currency_supplier_statement_only_totals_the_selected_currency(): void
    {
        $owner = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Multi Currency Supplier']);
        $this->makeBill($owner, $supplier, 'BILL-SAR-1', 2000, 'SAR');
        $this->makeBill($owner, $supplier, 'BILL-EUR-1', 300, 'EUR');

        // For a supplier, $lines carries bill totals as 'credit' and
        // payments as 'debit' (see supplierStatementLines) — totalReceived
        // (sum of credit) is the bills total here, not totalInvoiced.
        $defaultResponse = $this->actingAs($owner)->get(route('app.reports.account-statement', ['type' => 'supplier', 'supplier_id' => $supplier->id]));
        $defaultResponse->assertOk();
        $defaultResponse->assertViewHas('currency', 'SAR');
        $defaultResponse->assertViewHas('totalInvoiced', 0.0);
        $defaultResponse->assertViewHas('totalReceived', 2000.0);

        $eurResponse = $this->actingAs($owner)->get(route('app.reports.account-statement', ['type' => 'supplier', 'supplier_id' => $supplier->id, 'currency' => 'EUR']));
        $eurResponse->assertOk();
        $eurResponse->assertViewHas('currency', 'EUR');
        $eurResponse->assertViewHas('totalReceived', 300.0);
    }

    public function test_a_currency_never_used_by_the_party_is_ignored_and_falls_back_to_base_currency(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Single Currency Client']);
        $this->makeInvoice($owner, $client, 'INV-1', 1000, 'SAR');

        $response = $this->actingAs($owner)->get(route('app.reports.account-statement', ['type' => 'customer', 'client_id' => $client->id, 'currency' => 'GBP']));

        $response->assertOk();
        $response->assertViewHas('currency', 'SAR');
    }

    public function test_the_receivables_by_contact_report_only_sums_base_currency_activity(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Multi Currency Client']);
        $this->makeInvoice($owner, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($owner, $client, 'INV-USD-1', 500, 'USD');

        $response = $this->actingAs($owner)->get(route('app.reports.receivables-payables-by-contact', ['type' => 'receivables']));

        $response->assertOk();
        $response->assertViewHas('totals', fn ($totals) => abs($totals['debit'] - 1000.0) < 0.01);
    }

    public function test_the_pdf_download_respects_the_selected_currency(): void
    {
        $owner = $this->makeOwner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Multi Currency Client']);
        $this->makeInvoice($owner, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($owner, $client, 'INV-USD-1', 500, 'USD');

        $response = $this->actingAs($owner)->get(route('app.reports.account-statement', ['type' => 'customer', 'client_id' => $client->id, 'currency' => 'USD', 'export' => 'pdf']));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
    }
}
