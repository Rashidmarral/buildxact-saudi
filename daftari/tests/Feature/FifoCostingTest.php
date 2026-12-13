<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\InventoryCostConsumption;
use App\Models\InventoryCostLayer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FifoCostingTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(string $method = 'fifo'): array
    {
        $company = Company::create(['name' => 'Fifo Co.', 'slug' => 'ff-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'inventory_costing_method' => $method, 'zatca_integration_mode' => 'disabled']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Customer']);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Main', 'is_default' => true]);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'track_inventory' => true, 'type' => 'product', 'purchase_price' => 5, 'unit_price' => 100, 'vat_rate' => 15]);

        return [$company, $owner, $supplier, $client, $warehouse, $item];
    }

    private function postBill(User $owner, $supplier, $warehouse, $item, string $number, string $date, int $qty, float $price): Bill
    {
        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'warehouse_id' => $warehouse->id,
            'bill_number' => $number, 'status' => 'draft', 'bill_date' => $date,
            'subtotal' => $qty * $price, 'vat_total' => 0, 'total' => $qty * $price,
        ]);
        BillItem::create(['bill_id' => $bill->id, 'item_id' => $item->id, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => $price, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => $qty * $price]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        return $bill;
    }

    private function sell(User $owner, $client, $warehouse, $item, float $qty): Invoice
    {
        $inv = Invoice::create(['company_id' => $owner->company_id, 'client_id' => $client->id, 'warehouse_id' => $warehouse->id, 'invoice_number' => 'I-'.uniqid(), 'issue_date' => now(), 'due_date' => now()->addDays(30), 'status' => 'draft', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => $qty * 100, 'vat_total' => $qty * 15, 'total' => $qty * 115, 'discount_type' => 'fixed', 'discount_value' => 0]);
        InvoiceItem::create(['invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => $qty * 15, 'line_total' => $qty * 100]);
        $this->actingAs($owner)->post(route('app.invoices.send', $inv))->assertSessionDoesntHaveErrors();

        return $inv->fresh();
    }

    private function cogsOf(Invoice $invoice): float
    {
        $cogs = AccountMapping::resolve($invoice->company_id, 'COGS_DEFAULT');
        $entry = JournalEntry::where('source_type', 'invoice')->where('source_id', $invoice->id)->first();

        return (float) $entry->lines->where('account_id', $cogs?->id)->sum('debit');
    }

    public function test_oldest_layers_are_sold_first_and_cogs_follows_them(): void
    {
        [, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll();
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', '2026-02-01', 10, 20);

        $this->assertEqualsWithDelta(10.0, (float) $item->fresh()->purchase_price, 0.001);

        // 12 units: 10 @ 10 + 2 @ 20 = 140
        $first = $this->sell($owner, $client, $warehouse, $item, 12);
        $this->assertEqualsWithDelta(140.0, $this->cogsOf($first), 0.01);
        $this->assertEqualsWithDelta(20.0, (float) $item->fresh()->purchase_price, 0.001);

        // next 8 units all come from the 20 layer = 160
        $second = $this->sell($owner, $client, $warehouse, $item, 8);
        $this->assertEqualsWithDelta(160.0, $this->cogsOf($second), 0.01);
        $this->assertSame(0.0, (float) InventoryCostLayer::sum('quantity_remaining'));
    }

    public function test_stock_without_a_layer_is_costed_at_the_purchase_price(): void
    {
        [, $owner, , $client, $warehouse, $item] = $this->setUpAll();
        ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 10]);

        $invoice = $this->sell($owner, $client, $warehouse, $item, 4); // purchase_price 5
        $this->assertEqualsWithDelta(20.0, $this->cogsOf($invoice), 0.01);
        $this->assertSame(0, InventoryCostConsumption::count());
    }

    public function test_cancelling_an_invoice_gives_the_units_back_to_their_layers(): void
    {
        [, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll();
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', '2026-02-01', 10, 20);
        $invoice = $this->sell($owner, $client, $warehouse, $item, 12);

        $this->actingAs($owner)->post(route('app.invoices.cancel', $invoice))->assertSessionDoesntHaveErrors();

        $this->assertSame(0, InventoryCostConsumption::count());
        $this->assertSame([10.0, 10.0], InventoryCostLayer::orderBy('id')->pluck('quantity_remaining')->all());
        $this->assertEqualsWithDelta(10.0, (float) $item->fresh()->purchase_price, 0.001);
    }

    public function test_voiding_a_bill_removes_its_unsold_layer(): void
    {
        [, $owner, $supplier, , $warehouse, $item] = $this->setUpAll();
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', '2026-02-01', 10, 20);

        $this->actingAs($owner)->post(route('app.bills.void', $bill))->assertSessionDoesntHaveErrors();

        $this->assertSame(0.0, (float) InventoryCostLayer::where('bill_id', $bill->id)->sum('quantity_remaining'));
        $this->assertEqualsWithDelta(20.0, (float) $item->fresh()->purchase_price, 0.001);
    }

    public function test_other_costing_methods_never_create_layers(): void
    {
        [, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('standard');
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $invoice = $this->sell($owner, $client, $warehouse, $item, 3);

        $this->assertSame(0, InventoryCostLayer::count());
        $this->assertEqualsWithDelta(15.0, $this->cogsOf($invoice), 0.01); // standard: purchase_price 5 × 3
    }

    public function test_setting_accepts_fifo(): void
    {
        [$company, $owner] = $this->setUpAll('standard');
        $base = ['name' => $company->name, 'invoice_prefix' => 'INV', 'primary_customer_type' => 'b2b', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up'];
        $this->actingAs($owner)->put(route('app.settings.update'), $base + ['inventory_costing_method' => 'fifo'])->assertSessionHasNoErrors();
        $this->assertSame('fifo', $company->fresh()->inventory_costing_method);
    }
}
