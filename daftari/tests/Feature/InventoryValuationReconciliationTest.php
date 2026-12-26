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

class InventoryValuationReconciliationTest extends TestCase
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

    private function glInventory(Company $company): float
    {
        $acct = AccountMapping::resolve($company->id, 'INVENTORY_ASSET');

        return round((float) \App\Models\JournalEntryLine::withoutGlobalScopes()->where('account_id', $acct->id)->selectRaw('SUM(debit) - SUM(credit) as b')->value('b'), 2);
    }

    public function test_fifo_valuation_is_what_the_unsold_layers_cost_and_matches_the_books(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('fifo');
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', '2026-02-01', 10, 20);
        $this->sell($owner, $client, $warehouse, $item, 5);

        $r = $this->actingAs($owner)->get(route('app.inventory.valuation'));

        $r->assertOk();
        $this->assertSame(250.0, (float) $r->viewData('grandTotal'));          // 5 @ 10 + 10 @ 20
        $this->assertSame($this->glInventory($company), (float) $r->viewData('glBalance'));
        $row = $r->viewData('rows')->first();
        $this->assertSame(15.0, $row['quantity']);
        $this->assertEqualsWithDelta(16.6667, $row['avg_cost'], 0.001);
        $r->assertSee('Under FIFO, the cost shown');
        $r->assertDontSee('purchases were made above or below');
    }

    public function test_the_live_page_shows_the_books_balance_and_a_standard_cost_difference(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('standard');
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);   // standard cost is 5

        $r = $this->actingAs($owner)->get(route('app.inventory.valuation'));

        $this->assertSame(50.0, (float) $r->viewData('grandTotal'));           // 10 @ 5 standard
        $this->assertSame(100.0, (float) $r->viewData('glBalance'));           // 10 @ 10 paid
        $r->assertSee('Inventory account in the books on');
        $r->assertSee('purchases were made above or below');
    }

    public function test_weighted_average_has_no_difference_to_explain(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', '2026-02-01', 10, 20);

        $r = $this->actingAs($owner)->get(route('app.inventory.valuation'));

        $this->assertSame($this->glInventory($company), (float) $r->viewData('glBalance'));
        $this->assertSame(300.0, (float) $r->viewData('grandTotal'));
        $r->assertDontSee('purchases were made above or below');
    }

    public function test_layerless_and_over_layered_stock_is_valued_sensibly(): void
    {
        $layer = fn (float $qty, float $cost) => new \App\Models\InventoryCostLayer(['quantity_remaining' => $qty, 'unit_cost' => $cost]);

        // 10 units in layers (5 @ 10, 5 @ 20), 14 on the shelf: 4 unlayered at purchase price 8.
        $this->assertEqualsWithDelta((150 + 4 * 8) / 14, \App\Services\Inventory\FifoCosting::unitValue(collect([$layer(5, 10), $layer(5, 20)]), 14, 8), 0.0001);
        // More in the layers than on the shelf: average of the layers.
        $this->assertEqualsWithDelta(15.0, \App\Services\Inventory\FifoCosting::unitValue(collect([$layer(5, 10), $layer(5, 20)]), 6, 8), 0.0001);
        // No layers at all: purchase price.
        $this->assertSame(8.0, \App\Services\Inventory\FifoCosting::unitValue(collect(), 6, 8.0));
    }
}
