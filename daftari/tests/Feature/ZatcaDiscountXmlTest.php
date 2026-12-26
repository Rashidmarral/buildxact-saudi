<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\TaxRate;
use App\Services\Zatca\ZatcaXmlGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * How discounts are expressed in the ZATCA (UBL / EN16931) invoice XML:
 *  - a per-line discount is disclosed as BT-147 / BT-148 on cac:Price while
 *    PriceAmount stays the net price, and
 *  - a header discount is split into one document allowance per VAT
 *    category so each category's taxable amount reconciles (BR-S-08 etc).
 */
class ZatcaDiscountXmlTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Disc Trading Co.', 'slug' => 'disc-'.uniqid(), 'vat_number' => '300012345600003']);
        TaxRate::seedDefaults($this->company->id);
    }

    private function invoice(array $lines, float $discountTotal = 0): Invoice
    {
        $client = Client::create(['company_id' => $this->company->id, 'name' => 'Buyer']);
        $invoice = Invoice::create([
            'company_id' => $this->company->id, 'client_id' => $client->id, 'invoice_number' => 'D-'.uniqid(),
            'type' => 'standard', 'issue_date' => now()->toDateString(), 'currency' => 'SAR', 'discount_type' => 'fixed', 'discount_value' => $discountTotal,
        ]);
        foreach ($lines as $i => $data) {
            $line = new InvoiceItem($data + ['invoice_id' => $invoice->id, 'description' => 'Line '.$i, 'quantity' => 1, 'sort_order' => $i]);
            $line->recalculate();
            $line->save();
        }
        $invoice->refresh();
        $invoice->recalculateTotals();

        return $invoice->load('items.taxRate', 'company', 'client');
    }

    private function xpath(string $xml): \DOMXPath
    {
        $dom = new \DOMDocument();
        $dom->loadXML($xml);
        $x = new \DOMXPath($dom);
        $x->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $x->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');

        return $x;
    }

    public function test_a_line_discount_is_disclosed_on_the_price_with_the_net_price_unchanged(): void
    {
        $invoice = $this->invoice([[
            'quantity' => 2, 'unit_price' => 450, 'list_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20, 'vat_rate' => 15,
        ]]);

        $x = $this->xpath((new ZatcaXmlGenerator())->generate($invoice, '0100000', null, 'uuid-1', 1));

        $this->assertSame('450.00', $x->evaluate('string(//cac:InvoiceLine/cac:Price/cbc:PriceAmount)'));
        $this->assertSame('20.00', $x->evaluate('string(//cac:InvoiceLine/cac:Price/cac:AllowanceCharge/cbc:Amount)'));
        $this->assertSame('470.00', $x->evaluate('string(//cac:InvoiceLine/cac:Price/cac:AllowanceCharge/cbc:BaseAmount)'));
        $this->assertSame('false', $x->evaluate('string(//cac:InvoiceLine/cac:Price/cac:AllowanceCharge/cbc:ChargeIndicator)'));
        // The line is still quantity x net price, and the document allowance stays at zero.
        $this->assertSame('900.00', $x->evaluate('string(//cac:InvoiceLine/cbc:LineExtensionAmount)'));
        $this->assertSame('0.00', $x->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:AllowanceTotalAmount)'));
        $this->assertSame('900.00', $x->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount)'));
    }

    public function test_a_line_without_a_discount_has_no_base_amount_and_a_zero_allowance(): void
    {
        $invoice = $this->invoice([['unit_price' => 100, 'vat_rate' => 15]]);
        $x = $this->xpath((new ZatcaXmlGenerator())->generate($invoice, '0100000', null, 'uuid-2', 2));

        $this->assertSame('0.00', $x->evaluate('string(//cac:InvoiceLine/cac:Price/cac:AllowanceCharge/cbc:Amount)'));
        $this->assertSame(0, (int) $x->evaluate('count(//cac:InvoiceLine/cac:Price/cac:AllowanceCharge/cbc:BaseAmount)'));
    }

    public function test_a_header_discount_on_a_mixed_rate_invoice_is_split_per_vat_category_and_reconciles(): void
    {
        $zero = TaxRate::where('company_id', $this->company->id)->where('rate', 0)->first();
        $this->assertNotNull($zero, 'a 0% rate should be seeded');

        $invoice = $this->invoice([
            ['unit_price' => 600, 'vat_rate' => 15],
            ['unit_price' => 400, 'vat_rate' => 0, 'tax_rate_id' => $zero->id],
        ], 100);

        $x = $this->xpath((new ZatcaXmlGenerator())->generate($invoice, '0100000', null, 'uuid-3', 3));

        $allowances = [];
        foreach ($x->query('/*/cac:AllowanceCharge') as $a) {
            $allowances[$x->evaluate('string(cac:TaxCategory/cbc:Percent)', $a)] = (float) $x->evaluate('string(cbc:Amount)', $a);
        }
        $this->assertCount(2, $allowances, 'one allowance per VAT rate');
        $this->assertEquals(60.0, $allowances['15.00']);
        $this->assertEquals(40.0, $allowances['0.00']);
        $this->assertEqualsWithDelta(100.0, array_sum($allowances), 0.001);
        $this->assertSame('100.00', $x->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:AllowanceTotalAmount)'));

        // Per category: taxable = line nets - allowance (BR-S-08 / BR-Z-08).
        $taxable = [];
        foreach ($x->query('/*/cac:TaxTotal/cac:TaxSubtotal') as $sub) {
            $taxable[$x->evaluate('string(cac:TaxCategory/cbc:Percent)', $sub)] = (float) $x->evaluate('string(cbc:TaxableAmount)', $sub);
        }
        $this->assertEquals(540.0, $taxable['15.00']);
        $this->assertEquals(360.0, $taxable['0.00']);
        $this->assertEqualsWithDelta(900.0, array_sum($taxable), 0.001);
        $this->assertSame('900.00', $x->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount)'));
    }

    public function test_a_single_rate_header_discount_keeps_one_allowance_and_reconciles(): void
    {
        $invoice = $this->invoice([['unit_price' => 1000, 'vat_rate' => 15]], 100);
        $x = $this->xpath((new ZatcaXmlGenerator())->generate($invoice, '0100000', null, 'uuid-4', 4));

        $this->assertSame(1, (int) $x->evaluate('count(/*/cac:AllowanceCharge)'));
        $this->assertSame('100.00', $x->evaluate('string(/*/cac:AllowanceCharge/cbc:Amount)'));
        $this->assertSame('900.00', $x->evaluate('string(/*/cac:TaxTotal/cac:TaxSubtotal/cbc:TaxableAmount)'));
        $this->assertSame('135.00', $x->evaluate('string(/*/cac:TaxTotal/cac:TaxSubtotal/cbc:TaxAmount)'));
    }
}
