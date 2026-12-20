<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemSalesPriceTest extends TestCase
{
    use RefreshDatabase;

    private function sale(Company $c, Client $cl, Item $item, float $price, string $date, array $x = []): Invoice
    {
        static $n = 0;
        $inv = Invoice::create($x + [
            'company_id' => $c->id, 'client_id' => $cl->id, 'invoice_number' => 'INV-P'.(++$n), 'type' => 'standard', 'status' => 'sent',
            'issue_date' => $date, 'subtotal' => $price, 'discount_total' => 0, 'vat_total' => 0, 'total' => $price, 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);
        InvoiceItem::create(['invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => $item->name, 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => $price]);

        return $inv;
    }

    private function base(): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $item = Item::create(['company_id' => $c->id, 'name' => 'Tyre', 'item_type' => 'product', 'unit_price' => 600, 'vat_rate' => 15]);

        return [$c, $owner, $item, Client::create(['company_id' => $c->id, 'name' => 'Buyer A']), Client::create(['company_id' => $c->id, 'name' => 'Buyer B'])];
    }

    public function test_returns_the_latest_price_this_customer_paid_ignoring_other_customers_and_excluded_invoices(): void
    {
        [$c, $owner, $item, $a, $b] = $this->base();
        $this->sale($c, $a, $item, 500, '2026-01-10');
        $latest = $this->sale($c, $a, $item, 540, '2026-03-05');
        $this->sale($c, $b, $item, 999, '2026-04-01');                                 // another customer
        $this->sale($c, $a, $item, 111, '2026-05-01', ['status' => 'draft']);          // not counted
        $this->sale($c, $a, $item, 222, '2026-05-02', ['status' => 'cancelled']);
        $this->sale($c, $a, $item, 333, '2026-05-03', ['is_imported' => true]);

        $json = $this->actingAs($owner)->getJson(route('app.items.sales-prices', [$item, 'client_id' => $a->id]))->assertOk()->json();

        $this->assertEquals(540.0, $json['last']['price']);
        $this->assertSame($latest->invoice_number, $json['last']['invoice']);
        $this->assertSame('2026-03-05', $json['last']['date']);
        $this->assertCount(2, $json['history']);
    }

    public function test_no_customer_or_no_history_gives_no_hint(): void
    {
        [$c, $owner, $item, $a] = $this->base();

        $this->assertNull($this->actingAs($owner)->getJson(route('app.items.sales-prices', $item))->json('last'));
        $this->assertNull($this->actingAs($owner)->getJson(route('app.items.sales-prices', [$item, 'client_id' => $a->id]))->json('last'));
    }

    public function test_another_companys_item_is_not_found(): void
    {
        [, , $item] = $this->base();
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $outsider = User::factory()->create(['role' => 'owner', 'company_id' => $other->id, 'status' => 'active']);

        $this->actingAs($outsider)->getJson(route('app.items.sales-prices', $item))->assertNotFound();
    }

    public function test_the_invoice_and_quotation_forms_load_the_hint(): void
    {
        [, $owner] = $this->base();

        $this->actingAs($owner)->get(route('app.invoices.create'))->assertOk()->assertSee('sales-price-hint', false);
        $this->actingAs($owner)->get(route('app.quotations.create'))->assertOk()->assertSee('sales-price-hint', false);
    }
}
