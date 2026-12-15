<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InventoryAbcTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function world(): array
    {
        Carbon::setTestNow('2027-03-10');
        $company = Company::create(['name' => 'ABC Co', 'slug' => 'abc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Cl']);
        $this->actingAs($owner);

        return [$company, $owner, $client];
    }

    private function item(Company $c, string $name, float $cost = 10): Item
    {
        return Item::forceCreate(['company_id' => $c->id, 'name' => $name, 'unit_price' => 20, 'purchase_price' => $cost, 'track_inventory' => true, 'is_active' => true]);
    }

    private function sell(Company $c, Client $cl, Item $item, float $qty, float $price, string $date = '2027-02-01', string $status = 'sent', bool $imported = false): void
    {
        $inv = Invoice::forceCreate(['company_id' => $c->id, 'client_id' => $cl->id, 'invoice_number' => 'I-'.uniqid(), 'status' => $status, 'issue_date' => $date, 'currency' => 'SAR', 'subtotal' => $qty * $price, 'vat_total' => 0, 'total' => $qty * $price, 'is_imported' => $imported]);
        InvoiceItem::forceCreate(['invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => $item->name, 'quantity' => $qty, 'unit_price' => $price, 'vat_rate' => 15, 'vat_amount' => 0, 'line_total' => $qty * $price]);
    }

    public function test_items_are_classed_by_cumulative_sales_share(): void
    {
        [$company, , $client] = $this->world();
        $big = $this->item($company, 'Big');       // 8000  -> 80%
        $mid = $this->item($company, 'Mid');       // 1500  -> 15%
        $small = $this->item($company, 'Small');   // 400   -> 4%
        $tiny = $this->item($company, 'Tiny');     // 100   -> 1%
        $none = $this->item($company, 'Never sold');

        $this->sell($company, $client, $big, 80, 100);
        $this->sell($company, $client, $mid, 15, 100);
        $this->sell($company, $client, $small, 4, 100);
        $this->sell($company, $client, $tiny, 1, 100);
        $this->sell($company, $client, $big, 99, 100, '2027-02-02', 'draft');                     // ignored
        $this->sell($company, $client, $mid, 99, 100, '2027-02-02', 'sent', true);                // imported: ignored
        $this->sell($company, $client, $tiny, 99, 100, '2025-01-01');                             // outside 12 months

        $res = $this->get(route('app.inventory.abc'))->assertOk();
        $rows = $res->viewData('rows')->keyBy(fn ($r) => $r['item']->name);

        $this->assertSame('A', $rows['Big']['class']);
        $this->assertEquals(80.0, $rows['Big']['share']);
        $this->assertSame('B', $rows['Mid']['class']);          // 80% already used before it -> B
        $this->assertEquals(15.0, $rows['Mid']['share']);
        $this->assertSame('C', $rows['Small']['class']);        // 95% used before it -> C
        $this->assertSame('C', $rows['Tiny']['class']);
        $this->assertSame('C', $rows['Never sold']['class']);   // no value at all -> C
        $this->assertEquals(0.0, $rows['Never sold']['value']);
        $this->assertEquals(10000.0, $res->viewData('total'));
        $this->assertSame(1, $res->viewData('summary')['A']['items']);
        $this->assertEquals(80.0, $res->viewData('summary')['A']['share']);
    }

    public function test_period_changes_what_counts(): void
    {
        [$company, , $client] = $this->world();
        $a = $this->item($company, 'Old seller');
        $this->sell($company, $client, $a, 10, 100, '2026-06-01');          // ~9 months ago

        $this->assertEquals(0.0, $this->get(route('app.inventory.abc', ['months' => 6]))->viewData('total'));
        $this->assertEquals(1000.0, $this->get(route('app.inventory.abc', ['months' => 12]))->viewData('total'));
    }

    public function test_stock_value_basis_and_csv_export(): void
    {
        [$company, , $client] = $this->world();
        $wh = Warehouse::create(['company_id' => $company->id, 'name' => 'Main']);
        $pricey = $this->item($company, 'Pricey', 500);
        $cheap = $this->item($company, 'Cheap', 1);
        ItemStock::create(['item_id' => $pricey->id, 'warehouse_id' => $wh->id, 'quantity' => 10]);   // 5000
        ItemStock::create(['item_id' => $cheap->id, 'warehouse_id' => $wh->id, 'quantity' => 10]);    // 10

        $rows = $this->get(route('app.inventory.abc', ['basis' => 'stock']))->assertOk()->viewData('rows')->keyBy(fn ($r) => $r['item']->name);
        $this->assertSame('A', $rows['Pricey']['class']);
        $this->assertEquals(5000.0, $rows['Pricey']['value']);
        $this->assertSame('C', $rows['Cheap']['class']);

        $csv = $this->get(route('app.inventory.abc', ['basis' => 'stock', 'export' => 'csv']))->assertOk();
        $this->assertStringContainsString('Pricey', $csv->streamedContent() ?: $csv->getContent());
    }

    public function test_page_renders_with_no_items(): void
    {
        $this->world();
        $this->get(route('app.inventory.abc'))->assertOk()->assertSee('ABC analysis');
    }
}
