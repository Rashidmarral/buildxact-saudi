<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeightedAverageCostingTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(string $method): array
    {
        $company = Company::create(['name' => 'WA Co.', 'slug' => 'wa-'.uniqid(), 'inventory_costing_method' => $method]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Main']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'track_inventory' => true, 'purchase_price' => 10]);

        return [$company, $owner, $supplier, $warehouse, $item];
    }

    private function postBill(User $owner, $supplier, $warehouse, $item, string $number, int $qty, float $price): Bill
    {
        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'warehouse_id' => $warehouse->id,
            'bill_number' => $number, 'status' => 'draft', 'bill_date' => now()->toDateString(),
            'subtotal' => $qty * $price, 'vat_total' => 0, 'total' => $qty * $price,
        ]);
        BillItem::create(['bill_id' => $bill->id, 'item_id' => $item->id, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => $price, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => $qty * $price]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        return $bill;
    }

    public function test_weighted_average_blends_each_receipt_by_quantity_on_hand(): void
    {
        [$company, $owner, $supplier, $warehouse, $item] = $this->setUpAll('weighted_average');

        // 10 @ 10 on hand (cost 10), then 10 @ 20 more → average 15.
        ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10]);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', 10, 20);
        $this->assertEqualsWithDelta(15.00, (float) $item->fresh()->purchase_price, 0.001);

        // 20 on hand @ 15, then 20 @ 30 → 22.50.
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', 20, 30);
        $this->assertEqualsWithDelta(22.50, (float) $item->fresh()->purchase_price, 0.001);
        $this->assertSame(40.0, (float) ItemStock::where('item_id', $item->id)->sum('quantity'));
    }

    public function test_first_receipt_with_nothing_on_hand_takes_the_bill_price(): void
    {
        [$company, $owner, $supplier, $warehouse, $item] = $this->setUpAll('weighted_average');
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', 5, 18);
        $this->assertEqualsWithDelta(18.00, (float) $item->fresh()->purchase_price, 0.001);
    }

    public function test_standard_costing_never_changes_the_purchase_price(): void
    {
        [$company, $owner, $supplier, $warehouse, $item] = $this->setUpAll('standard');
        ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10]);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', 10, 20);
        $this->assertEqualsWithDelta(10.00, (float) $item->fresh()->purchase_price, 0.001);
    }

    public function test_setting_saves_and_rejects_unknown_methods(): void
    {
        [$company, $owner] = $this->setUpAll('standard');
        $base = ['name' => $company->name, 'invoice_prefix' => 'INV', 'primary_customer_type' => 'b2b', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up'];

        $this->actingAs($owner)->put(route('app.settings.update'), $base + ['inventory_costing_method' => 'weighted_average'])->assertSessionHasNoErrors();
        $this->assertSame('weighted_average', $company->fresh()->inventory_costing_method);
        $this->put(route('app.settings.update'), $base + ['inventory_costing_method' => 'fifo'])->assertSessionHasErrors('inventory_costing_method');
    }
}
