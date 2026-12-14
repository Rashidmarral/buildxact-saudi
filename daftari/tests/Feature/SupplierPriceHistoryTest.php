<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Company;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierPriceHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function bill(Company $company, Supplier $supplier, Item $item, string $number, string $date, float $price, string $status = 'posted'): void
    {
        $bill = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => $number, 'status' => $status, 'bill_date' => $date, 'subtotal' => $price, 'vat_total' => 0, 'total' => $price]);
        BillItem::create(['bill_id' => $bill->id, 'item_id' => $item->id, 'description' => 'x', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => $price]);
    }

    public function test_returns_last_price_from_the_supplier_and_cheapest_elsewhere(): void
    {
        $company = Company::create(['name' => 'S Co.', 'slug' => 's-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $a = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier A']);
        $b = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier B']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'type' => 'product']);

        $this->bill($company, $a, $item, 'B-1', now()->subDays(60)->toDateString(), 12);
        $this->bill($company, $a, $item, 'B-2', now()->subDays(10)->toDateString(), 14);
        $this->bill($company, $b, $item, 'B-3', now()->subDays(20)->toDateString(), 11);
        $this->bill($company, $b, $item, 'B-4', now()->subDays(5)->toDateString(), 5, 'draft'); // drafts ignored
        $this->bill($company, $b, $item, 'B-5', now()->subDays(900)->toDateString(), 1); // too old

        $json = $this->actingAs($owner)->getJson(route('app.items.purchase-prices', [$item, 'supplier_id' => $a->id]))->assertOk()->json();

        $this->assertSame(14.0, (float) $json['last']['price']);
        $this->assertSame('B-2', $json['last']['bill']);
        $this->assertCount(2, $json['history']);
        $this->assertSame(11.0, (float) $json['cheapest_other']['price']);
        $this->assertSame('Supplier B', $json['cheapest_other']['supplier']);
    }

    public function test_without_supplier_returns_cheapest_overall_and_forms_include_the_hint(): void
    {
        $company = Company::create(['name' => 'S Co.', 'slug' => 's-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $a = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier A']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'type' => 'product']);
        $this->bill($company, $a, $item, 'B-1', now()->subDays(3)->toDateString(), 9);

        $json = $this->actingAs($owner)->getJson(route('app.items.purchase-prices', $item))->assertOk()->json();
        $this->assertNull($json['last']);
        $this->assertSame(9.0, (float) $json['cheapest_other']['price']);

        $this->get(route('app.bills.create'))->assertOk()->assertSee('purchase-prices', false);
        $this->get(route('app.purchase-orders.create'))->assertOk()->assertSee('purchase-prices', false);
    }

    public function test_other_companies_prices_are_not_visible(): void
    {
        $company = Company::create(['name' => 'S Co.', 'slug' => 's-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $other = Company::create(['name' => 'O Co.', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $otherItem = Item::create(['company_id' => $other->id, 'name' => 'Theirs', 'type' => 'product']);

        $this->actingAs($owner)->getJson(route('app.items.purchase-prices', $otherItem))->assertNotFound();
    }
}
