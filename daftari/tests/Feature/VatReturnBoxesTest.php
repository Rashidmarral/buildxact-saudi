<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\CustomsDeclaration;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Accounting\VatReturnBoxesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VatReturnBoxesTest extends TestCase
{
    use RefreshDatabase;

    private function setup2(): array
    {
        $company = Company::create(['name' => 'VB Co.', 'slug' => 'vb-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C', 'client_code' => 'C1']);

        return [$company, $owner, $client];
    }

    private function invoice(Company $company, Client $client, array $lines): Invoice
    {
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'issue_date' => '2027-03-10', 'status' => 'sent', 'currency' => $company->currency, 'exchange_rate' => 1,
            'subtotal' => 0, 'vat_total' => 0, 'total' => 0,
        ]);
        foreach ($lines as [$price, $vatRate, $taxRateId]) {
            InvoiceItem::create([
                'invoice_id' => $invoice->id, 'description' => 'L', 'quantity' => 1, 'unit_price' => $price,
                'vat_rate' => $vatRate, 'tax_rate_id' => $taxRateId, 'vat_amount' => round($price * $vatRate / 100, 2),
                'line_total' => round($price * (1 + $vatRate / 100), 2),
            ]);
        }
        $invoice->recalculateTotals();

        return $invoice->fresh();
    }

    public function test_sales_are_split_into_standard_export_and_exempt_boxes(): void
    {
        [$company, , $client] = $this->setup2();
        $export = TaxRate::create(['company_id' => $company->id, 'name' => 'Export', 'rate' => 0, 'type' => TaxRate::TYPE_ZERO_RATED, 'exemption_reason_code' => 'VATEX-SA-32']);
        $exempt = TaxRate::create(['company_id' => $company->id, 'name' => 'Fin', 'rate' => 0, 'type' => TaxRate::TYPE_EXEMPT, 'exemption_reason_code' => 'VATEX-SA-29']);

        $this->invoice($company, $client, [[1000, 15, null], [500, 0, $export->id], [200, 0, $exempt->id], [300, 0, null]]);

        $boxes = app(VatReturnBoxesService::class)->calculate($company, '2027-03-01', '2027-03-31');

        $this->assertEquals(1000.0, $boxes['sales']['standard']['amount']);
        $this->assertEquals(150.0, $boxes['sales']['standard']['vat']);
        $this->assertEquals(500.0, $boxes['sales']['exports']['amount']);
        $this->assertEquals(200.0, $boxes['sales']['exempt']['amount']);
        $this->assertEquals(300.0, $boxes['sales']['zero_domestic']['amount']);
        $this->assertEquals(150.0, $boxes['totals']['sales_vat']);
    }

    public function test_credit_note_lands_in_adjustments_and_reduces_output_vat(): void
    {
        [$company, , $client] = $this->setup2();
        $invoice = $this->invoice($company, $client, [[1000, 15, null]]);

        $note = CreditNote::create([
            'company_id' => $company->id, 'invoice_id' => $invoice->id, 'client_id' => $client->id,
            'credit_note_number' => 'CN-1', 'issue_date' => '2027-03-15', 'status' => 'issued',
            'subtotal' => 200, 'vat_total' => 30, 'total' => 230, 'currency' => $company->currency, 'exchange_rate' => 1,
        ]);

        $boxes = app(VatReturnBoxesService::class)->calculate($company, '2027-03-01', '2027-03-31');

        $this->assertEquals(-200.0, $boxes['sales']['standard']['adjustment']);
        $this->assertEquals(-30.0, $boxes['sales']['standard']['vat_adjustment']);
        $this->assertEquals(120.0, $boxes['totals']['sales_vat']);
        $this->assertEquals(30.0, $boxes['totals']['credit_note_vat']);
    }

    public function test_customs_import_vat_shows_in_report_input_tax(): void
    {
        [$company, $owner] = $this->setup2();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'S', 'type' => 'company']);
        CustomsDeclaration::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'declaration_number' => 'CD-1',
            'declaration_date' => '2027-03-12', 'customs_value' => 1000, 'customs_duty' => 50, 'vat_rate' => 15, 'vat_amount' => 157.5,
        ]);

        $boxes = app(VatReturnBoxesService::class)->calculate($company, '2027-03-01', '2027-03-31');
        $this->assertEquals(1050.0, $boxes['purchases']['imports_customs']['amount']);
        $this->assertEquals(157.5, $boxes['purchases']['imports_customs']['vat']);

        $this->actingAs($owner)->get(route('app.reports.vat', ['period' => 'custom', 'from' => '2027-03-01', 'to' => '2027-03-31']))
            ->assertOk()->assertSee('VAT return boxes')->assertViewHas('inputTaxPurchases', 157.5);
    }

    public function test_reverse_charge_bill_self_assesses_vat_in_ledger_and_return(): void
    {
        [$company, $owner] = $this->setup2();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Foreign', 'type' => 'company', 'is_resident' => false]);

        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'draft',
            'bill_date' => '2027-03-10', 'currency' => $company->currency, 'exchange_rate' => 1, 'reverse_charge' => true,
        ]);
        BillItem::create(['bill_id' => $bill->id, 'description' => 'SaaS', 'quantity' => 1, 'unit_price' => 1000, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 1000]);
        $bill->recalculateTotals();

        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionHasNoErrors();

        $bill->refresh();
        $this->assertSame('posted', $bill->status);
        $this->assertEquals(150.0, (float) $bill->reverse_charge_vat);

        $out = AccountMapping::resolve($company->id, 'VAT_OUTPUT');
        $in = AccountMapping::resolve($company->id, 'VAT_INPUT');
        $this->assertEquals(150.0, (float) \App\Models\JournalEntryLine::where('account_id', $out->id)->sum('credit'));
        $this->assertEquals(150.0, (float) \App\Models\JournalEntryLine::where('account_id', $in->id)->sum('debit'));

        $boxes = app(VatReturnBoxesService::class)->calculate($company, '2027-03-01', '2027-03-31');
        $this->assertEquals(1000.0, $boxes['purchases']['imports_reverse_charge']['amount']);
        $this->assertEquals(150.0, $boxes['purchases']['imports_reverse_charge']['vat']);

        $this->actingAs($owner)->get(route('app.reports.vat', ['period' => 'custom', 'from' => '2027-03-01', 'to' => '2027-03-31']))
            ->assertViewHas('outputTax', 150.0)
            ->assertViewHas('inputTaxPurchases', 150.0);

        $this->actingAs($owner)->post(route('app.bills.void', $bill))->assertSessionHasNoErrors();
        $this->assertEquals(150.0, (float) \App\Models\JournalEntryLine::where('account_id', $out->id)->sum('debit'));
    }
}
