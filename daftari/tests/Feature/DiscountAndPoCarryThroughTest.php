<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use App\Models\SalesOrder;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\Zatca\ZatcaXmlGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Line discounts and the customer PO must survive quotation → sales order → invoice, recurring generation, the API and the ZATCA XML. */
class DiscountAndPoCarryThroughTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(array $extra = []): array
    {
        $company = Company::create(['name' => 'Carry Co.', 'slug' => 'carry-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'vat_number' => '300012345600003'] + $extra);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Buyer']);

        return [$company, $owner, $client];
    }

    public function test_a_discounted_quotation_line_flows_to_the_sales_order_and_the_invoice(): void
    {
        [$company, $owner, $client] = $this->setUpCompany(['line_discounts_enabled' => true]);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'unit_price' => 470, 'vat_rate' => 15, 'is_active' => true, 'type' => 'product']);
        $quotation = Quotation::create(['company_id' => $company->id, 'client_id' => $client->id, 'quotation_number' => 'Q-1', 'issue_date' => now(), 'valid_until' => now()->addDays(10), 'status' => 'issued', 'currency' => 'SAR', 'discount_type' => 'fixed', 'discount_value' => 0]);
        $quotation->items()->create(['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 2, 'unit_price' => 450, 'list_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20, 'vat_rate' => 15, 'vat_amount' => 135, 'line_total' => 1035, 'sort_order' => 0]);

        $this->actingAs($owner)->post(route('app.quotations.sales-order', $quotation))->assertRedirect();
        $order = SalesOrder::firstOrFail();
        $line = $order->items()->first();
        $this->assertSame(470.0, (float) $line->list_price);
        $this->assertTrue($line->hasLineDiscount());
        $this->actingAs($owner)->get(route('app.sales-orders.show', $order))->assertOk()->assertSee('470.00');

        $this->actingAs($owner)->post(route('app.sales-orders.confirm', $order));
        $this->actingAs($owner)->post(route('app.sales-orders.invoice', $order), ['qty' => [$line->id => 2]])->assertSessionHasNoErrors();

        $invoiceLine = Invoice::firstOrFail()->items()->first();
        $this->assertSame(450.0, (float) $invoiceLine->unit_price);
        $this->assertSame(470.0, (float) $invoiceLine->list_price);
        $this->assertSame(20.0, (float) $invoiceLine->discount_value);
    }

    public function test_recurring_invoice_stores_discounts_and_po_and_generates_them(): void
    {
        [$company, $owner, $client] = $this->setUpCompany(['line_discounts_enabled' => true, 'customer_po_enabled' => true]);

        $this->actingAs($owner)->post(route('app.recurring-invoices.store'), [
            'title' => 'Retainer', 'client_id' => $client->id, 'type' => 'standard', 'frequency' => 'monthly', 'due_days' => 30,
            'start_date' => now()->toDateString(), 'customer_po' => 'PO-RET-9',
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 470, 'vat_rate' => 15, 'discount_type' => 'fixed', 'discount_value' => 20]],
        ])->assertSessionDoesntHaveErrors();

        $recurring = RecurringInvoice::firstOrFail();
        $tpl = $recurring->items()->first();
        $this->assertSame('PO-RET-9', $recurring->customer_po);
        $this->assertSame(450.0, (float) $tpl->unit_price);
        $this->assertSame(470.0, (float) $tpl->list_price);

        $invoice = $recurring->generateInvoice();
        $this->assertSame('PO-RET-9', $invoice->customer_po);
        $line = $invoice->items()->first();
        $this->assertSame(450.0, (float) $line->unit_price);
        $this->assertSame(20.0, (float) $line->discount_value);
        $this->assertEqualsWithDelta(517.5, (float) $invoice->fresh()->total, 0.01);
    }

    public function test_recurring_discount_is_ignored_when_the_company_setting_is_off(): void
    {
        [$company, $owner, $client] = $this->setUpCompany();

        $this->actingAs($owner)->post(route('app.recurring-invoices.store'), [
            'title' => 'Retainer', 'client_id' => $client->id, 'type' => 'standard', 'frequency' => 'monthly', 'due_days' => 30,
            'start_date' => now()->toDateString(), 'customer_po' => 'PO-X',
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 470, 'vat_rate' => 15, 'discount_type' => 'fixed', 'discount_value' => 20]],
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame(470.0, (float) RecurringInvoiceItem::firstOrFail()->unit_price);
        $this->assertNull(RecurringInvoiceItem::first()->list_price);
        $this->assertNull(RecurringInvoice::first()->generateInvoice()->customer_po, 'PO stays off when the company does not use it');
    }

    private function zatcaInvoice(Company $company, Client $client, ?string $po): Invoice
    {
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'Z-'.uniqid(), 'type' => 'standard', 'issue_date' => now()->toDateString(), 'currency' => 'SAR', 'discount_type' => 'fixed', 'discount_value' => 0, 'customer_po' => $po]);
        $line = new InvoiceItem(['invoice_id' => $invoice->id, 'description' => 'L', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15, 'sort_order' => 0]);
        $line->recalculate();
        $line->save();
        $invoice->refresh()->recalculateTotals();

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

    public function test_the_po_is_an_order_reference_in_the_zatca_xml_only_when_enabled_and_in_ubl_order(): void
    {
        [$company, , $client] = $this->setUpCompany(['customer_po_enabled' => true]);
        $x = $this->xpath((new ZatcaXmlGenerator())->generate($this->zatcaInvoice($company, $client, 'PO-5521'), '0100000', null, 'uuid-1', 1));

        $this->assertSame('PO-5521', $x->evaluate('string(/*/cac:OrderReference/cbc:ID)'));
        // UBL sequence: OrderReference comes after TaxCurrencyCode and before the ICV AdditionalDocumentReference.
        $names = [];
        foreach ($x->query('/*/*') as $n) {
            $names[] = $n->nodeName;
        }
        $this->assertLessThan(array_search('cac:AdditionalDocumentReference', $names, true), array_search('cac:OrderReference', $names, true));
        $this->assertGreaterThan(array_search('cbc:TaxCurrencyCode', $names, true), array_search('cac:OrderReference', $names, true));

        $off = Company::create(['name' => 'Off Co.', 'slug' => 'off-'.uniqid(), 'vat_number' => '300012345600003']);
        TaxRate::seedDefaults($off->id);
        $offClient = Client::create(['company_id' => $off->id, 'name' => 'B']);
        $y = $this->xpath((new ZatcaXmlGenerator())->generate($this->zatcaInvoice($off, $offClient, 'PO-HIDDEN'), '0100000', null, 'uuid-2', 1));
        $this->assertSame(0, $y->query('/*/cac:OrderReference')->length);
    }

    public function test_api_exposes_the_po_and_line_discount_only_when_present(): void
    {
        [$company, $owner, $client] = $this->setUpCompany(['customer_po_enabled' => true, 'line_discounts_enabled' => true]);
        $invoice = $this->zatcaInvoice($company, $client, 'PO-API');
        $invoice->items()->first()->update(['list_price' => 120, 'unit_price' => 100, 'discount_type' => 'fixed', 'discount_value' => 20]);

        \Laravel\Sanctum\Sanctum::actingAs($owner, ['read']);
        $json = $this->getJson(route('api.v1.invoices.show', $invoice))->assertOk()->json();

        $this->assertSame('PO-API', $json['customer_po']);
        $this->assertEquals(120, $json['items'][0]['list_price']);
        $this->assertEquals(20, $json['items'][0]['discount_per_unit']);
    }
}
