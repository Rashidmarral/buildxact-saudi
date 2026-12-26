<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\Currency;
use App\Models\JournalEntryLine;
use App\Models\PurchaseReturn;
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

class PurchaseReturnInventoryTest extends TestCase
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

    private function balanceOf(Company $company, string $key): float
    {
        $acct = AccountMapping::resolve($company->id, $key);

        return round((float) JournalEntryLine::withoutGlobalScopes()->where('account_id', $acct->id)->selectRaw('SUM(debit) - SUM(credit) as b')->value('b'), 2);
    }

    private function issueReturn(User $owner, Bill $bill, float $qty, float $price, bool $linked = true): PurchaseReturn
    {
        $line = $bill->items()->first();
        $this->actingAs($owner)->post(route('app.purchase-returns.store'), [
            'bill_id' => $bill->id, 'issue_date' => '2026-01-05',
            'items' => [['bill_item_id' => $linked ? $line->id : null, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => $price, 'vat_rate' => 0]],
        ])->assertSessionDoesntHaveErrors();

        return PurchaseReturn::latest('id')->firstOrFail();
    }

    private function entryBalanced(PurchaseReturn $return): void
    {
        $entry = JournalEntry::where('source_type', 'purchase_return')->where('source_id', $return->id)->firstOrFail();
        $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'), 0.001);
    }

    public function test_returned_goods_leave_inventory_and_the_books_match_the_valuation(): void
    {
        foreach (['weighted_average', 'fifo', 'standard'] as $method) {
            [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll($method);
            $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-'.$method, '2026-01-01', 10, 10);
            $expensesBefore = $this->balanceOf($company, 'DEFAULT_OPERATING_EXPENSES');

            $return = $this->issueReturn($owner, $bill, 4, 10);

            $this->assertSame(60.0, $this->balanceOf($company, 'INVENTORY_ASSET'), $method);
            $this->assertSame($expensesBefore, $this->balanceOf($company, 'DEFAULT_OPERATING_EXPENSES'), $method);
            $this->entryBalanced($return);
        }
    }

    public function test_the_valuation_page_and_the_ledger_agree_after_a_return(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->issueReturn($owner, $bill, 4, 10);

        $r = $this->actingAs($owner)->get(route('app.inventory.valuation'));

        $this->assertSame(60.0, (float) $r->viewData('grandTotal'));
        $this->assertSame(60.0, (float) $r->viewData('glBalance'));
    }

    public function test_voiding_a_return_puts_the_stock_value_back(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $return = $this->issueReturn($owner, $bill, 4, 10);

        $this->actingAs($owner)->post(route('app.purchase-returns.void', $return))->assertSessionDoesntHaveErrors();

        $this->assertSame(100.0, $this->balanceOf($company, 'INVENTORY_ASSET'));
        $this->assertSame(0.0, $this->balanceOf($company, 'DEFAULT_OPERATING_EXPENSES'));
    }

    public function test_the_return_is_valued_at_the_discounted_cost_the_bill_capitalized(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'warehouse_id' => $warehouse->id,
            'bill_number' => 'B-D', 'status' => 'draft', 'bill_date' => '2026-01-01',
            'subtotal' => 100, 'discount_total' => 20, 'vat_total' => 0, 'total' => 80,
        ]);
        BillItem::create(['bill_id' => $bill->id, 'item_id' => $item->id, 'description' => 'Widget', 'quantity' => 10, 'unit_price' => 10, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 100]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();
        $this->assertSame(80.0, $this->balanceOf($company, 'INVENTORY_ASSET'));

        $return = $this->issueReturn($owner, $bill->fresh(), 4, 10);   // 4 of 10 units: 4 x 8 = 32 out of Inventory

        $this->assertSame(48.0, $this->balanceOf($company, 'INVENTORY_ASSET'));
        $this->assertSame(-8.0, $this->balanceOf($company, 'DEFAULT_OPERATING_EXPENSES'));   // the 40 owed less 32 of stock cost
        $this->entryBalanced($return);
    }

    public function test_a_line_that_is_not_a_tracked_stock_line_still_credits_expenses(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);

        $return = $this->issueReturn($owner, $bill, 2, 10, false);   // freeform line, no bill line behind it

        $this->assertSame(100.0, $this->balanceOf($company, 'INVENTORY_ASSET'));
        $this->assertSame(-20.0, $this->balanceOf($company, 'DEFAULT_OPERATING_EXPENSES'));
        $this->entryBalanced($return);
    }

    public function test_a_return_at_another_price_puts_the_difference_to_expenses(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);

        $return = $this->issueReturn($owner, $bill, 4, 12);   // credited 48, stock cost 40

        $this->assertSame(60.0, $this->balanceOf($company, 'INVENTORY_ASSET'));
        $this->assertSame(-8.0, $this->balanceOf($company, 'DEFAULT_OPERATING_EXPENSES'));
        $this->entryBalanced($return);
    }

    public function test_with_price_variances_on_the_return_leaves_inventory_at_standard_cost(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('standard');
        $company->update(['inventory_ppv_enabled' => true]);
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);   // paid 100, standard 50
        $this->assertSame(50.0, $this->balanceOf($company, 'INVENTORY_ASSET'));

        $return = $this->issueReturn($owner, $bill, 4, 10);   // 4 units: standard 20, variance 20

        $this->assertSame(30.0, $this->balanceOf($company, 'INVENTORY_ASSET'));
        $this->assertSame(30.0, $this->balanceOf($company, 'PURCHASE_PRICE_VARIANCE'));
        $this->assertSame(0.0, $this->balanceOf($company, 'DEFAULT_OPERATING_EXPENSES'));
        $this->entryBalanced($return);

        $r = $this->actingAs($owner)->get(route('app.inventory.valuation'));
        $this->assertSame(30.0, (float) $r->viewData('grandTotal'));
        $this->assertSame(30.0, (float) $r->viewData('glBalance'));
    }

    public function test_a_foreign_currency_bill_is_returned_at_its_base_currency_cost(): void
    {
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$']);
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'warehouse_id' => $warehouse->id,
            'bill_number' => 'B-USD', 'status' => 'draft', 'bill_date' => '2026-01-01', 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 100, 'vat_total' => 0, 'total' => 100,
        ]);
        BillItem::create(['bill_id' => $bill->id, 'item_id' => $item->id, 'description' => 'Widget', 'quantity' => 10, 'unit_price' => 10, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 100]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();
        $this->assertSame(375.0, $this->balanceOf($company, 'INVENTORY_ASSET'));

        $this->actingAs($owner)->post(route('app.purchase-returns.store'), [
            'bill_id' => $bill->id, 'issue_date' => '2026-01-05', 'currency' => 'USD', 'exchange_rate' => 3.75,
            'items' => [['bill_item_id' => $bill->items()->first()->id, 'description' => 'Widget', 'quantity' => 4, 'unit_price' => 10, 'vat_rate' => 0]],
        ])->assertSessionDoesntHaveErrors();
        $issued = PurchaseReturn::latest('id')->firstOrFail();

        $this->assertSame(225.0, $this->balanceOf($company, 'INVENTORY_ASSET'));   // 375 - 4 x 37.5
        $this->entryBalanced($issued);
    }
}
