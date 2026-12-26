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

class ItemCategoriesTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $c = Company::create(['name' => 'K', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
    }

    private function item(User $u, string $name, ?string $category, float $price = 100, float $cost = 60): Item
    {
        return Item::create(['company_id' => $u->company_id, 'name' => $name, 'category' => $category, 'item_type' => 'physical', 'unit' => 'unit', 'unit_code' => 'PCE', 'unit_price' => $price, 'purchase_price' => $cost, 'vat_rate' => 15, 'is_active' => true]);
    }

    public function test_a_new_category_takes_the_spelling_of_an_existing_one(): void
    {
        $u = $this->owner();
        $this->actingAs($u);
        $this->item($u, 'A', 'Spare Parts');

        $this->assertSame('Spare Parts', Item::canonicalCategory('  spare parts '));
        $this->assertSame('Tyres', Item::canonicalCategory('Tyres'));
        $this->assertNull(Item::canonicalCategory('   '));
        $this->assertSame(['Spare Parts'], Item::categoryNames()->all());
    }

    public function test_the_item_list_filters_by_category(): void
    {
        $u = $this->owner();
        $this->actingAs($u);
        $this->item($u, 'Brake pad', 'Spare Parts');
        $this->item($u, 'Wiper', 'spare parts');
        $this->item($u, 'Tyre X', 'Tyres');
        $this->item($u, 'Mystery', null);

        $this->get(route('app.items.index', ['category' => 'SPARE PARTS']))->assertOk()->assertSee('Brake pad')->assertSee('Wiper')->assertDontSee('Tyre X');
        $this->get(route('app.items.index', ['category' => '__none']))->assertOk()->assertSee('Mystery')->assertDontSee('Brake pad');
    }

    public function test_profitability_can_be_grouped_by_category(): void
    {
        $u = $this->owner();
        $this->actingAs($u);
        $client = Client::create(['company_id' => $u->company_id, 'name' => 'C']);
        $inv = Invoice::create(['company_id' => $u->company_id, 'client_id' => $client->id, 'invoice_number' => 'I-1', 'type' => 'simplified', 'status' => 'sent', 'issue_date' => now(), 'due_date' => now(), 'subtotal' => 0, 'vat_amount' => 0, 'total' => 0]);
        foreach ([['Brake pad', 'Spare Parts'], ['Wiper', 'spare parts'], ['Tyre X', 'Tyres']] as [$name, $cat]) {
            $item = $this->item($u, $name, $cat);
            InvoiceItem::create(['invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => $name, 'quantity' => 2, 'unit_price' => 100, 'unit_cost' => 60, 'vat_rate' => 15, 'vat_amount' => 30, 'line_total' => 230]);
        }

        $page = $this->get(route('app.inventory.profitability', ['group' => 'category']))->assertOk();
        $page->assertSee('Spare Parts')->assertSee('Tyres')->assertDontSee('Brake pad');

        $csv = $this->get(route('app.inventory.profitability', ['group' => 'category', 'export' => 'csv']))->streamedContent();
        $this->assertStringContainsString('"Spare Parts",4,400.00,240.00,160.00,40.0', $csv);
        $this->assertStringContainsString('Tyres,2,200.00,120.00,80.00,40.0', $csv);

        $this->get(route('app.inventory.profitability'))->assertOk()->assertSee('Brake pad');
    }
}
