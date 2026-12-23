<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\BankAccount;
use App\Models\PaymentVoucher;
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

class StockOutControlTest extends TestCase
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

    private function pay(User $owner, Bill $bill, $supplier, BankAccount $bank, float $amount, array $extra = [])
    {
        return $this->actingAs($owner)->post(route('app.payment-vouchers.store'), array_merge([
            'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => 'Supplier', 'bill_id' => $bill->id,
            'bank_account_id' => $bank->id, 'date' => '2026-01-03', 'amount' => $amount, 'method' => 'cash',
        ], $extra));
    }

    private function fixture(string $method = 'weighted_average'): array
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll($method);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'bank_name' => 'Bank', 'type' => 'bank', 'is_active' => true]);
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);   // 100 owed

        return [$company, $owner, $supplier, $bank, $bill];
    }

    private function payVoucher(User $owner, $supplier, BankAccount $bank, Bill $bill, float $amount): void
    {
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'bill_id' => $bill->id,
            'payee_name' => 'Supplier', 'amount' => $amount, 'date' => now()->toDateString(), 'method' => 'cash',
        ])->assertSessionDoesntHaveErrors();
    }

    private function stocked(string $mode, int $qty = 5): array
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $company->update(['stock_control' => $mode]);
        $owner = $owner->fresh();
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', $qty, 10);

        return [$company, $owner, $client, $warehouse, $item, $bill];
    }

    private function onHand($item): float
    {
        return (float) \App\Models\ItemStock::where('item_id', $item->id)->sum('quantity');
    }

    private function writeDown($owner, $item, $warehouse, float $qty, string $type = 'decrease')
    {
        return $this->actingAs($owner)->post(route('app.stock-adjustments.store'), ['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'type' => $type, 'quantity' => $qty, 'reason' => 'x']);
    }

    public function test_block_refuses_a_write_down_above_what_is_on_hand(): void
    {
        [, $owner, , $warehouse, $item] = $this->stocked('block');

        $this->writeDown($owner, $item, $warehouse, 8)->assertSessionHas('error');

        $this->assertSame(5.0, $this->onHand($item));
        $this->assertSame(0, \App\Models\StockAdjustment::count());
    }

    public function test_block_allows_a_write_down_up_to_the_stock_on_hand(): void
    {
        [, $owner, , $warehouse, $item] = $this->stocked('block');

        $this->writeDown($owner, $item, $warehouse, 5)->assertSessionMissing('error');

        $this->assertSame(0.0, $this->onHand($item));
    }

    public function test_warn_lets_the_write_down_through_with_a_warning(): void
    {
        [, $owner, , $warehouse, $item] = $this->stocked('warn');

        $this->writeDown($owner, $item, $warehouse, 8)->assertSessionHas('warning');

        $this->assertSame(-3.0, $this->onHand($item));
    }

    public function test_off_changes_nothing(): void
    {
        [, $owner, , $warehouse, $item] = $this->stocked('off');

        $this->writeDown($owner, $item, $warehouse, 8)->assertSessionMissing('error')->assertSessionMissing('warning');

        $this->assertSame(-3.0, $this->onHand($item));
    }

    public function test_block_refuses_a_project_material_issue_above_stock(): void
    {
        [$company, $owner, , $warehouse, $item] = $this->stocked('block');
        $project = \App\Models\Project::create(['company_id' => $company->id, 'code' => 'PRJ-A', 'name' => 'Project A', 'status' => 'active']);
        $issue = fn (float $qty) => $this->actingAs($owner)->post(route('app.projects.material-issues.store', $project), ['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => $qty, 'issued_at' => now()->toDateString()]);

        $issue(8)->assertSessionHas('error');
        $this->assertSame(5.0, $this->onHand($item));
        $this->assertSame(0, $project->materialIssues()->count());

        $issue(4)->assertSessionMissing('error');
        $this->assertSame(1.0, $this->onHand($item));
    }

    public function test_block_refuses_a_purchase_return_of_goods_already_sold(): void
    {
        [, $owner, $client, $warehouse, $item, $bill] = $this->stocked('block', 10);
        $this->sell($owner, $client, $warehouse, $item, 8);   // 2 left on hand
        $return = fn (float $qty) => $this->actingAs($owner)->post(route('app.purchase-returns.store'), [
            'bill_id' => $bill->id, 'issue_date' => now()->toDateString(),
            'items' => [['bill_item_id' => $bill->items()->first()->id, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => 10, 'vat_rate' => 0]],
        ]);

        $return(5)->assertSessionHas('error');
        $this->assertSame(0, \App\Models\PurchaseReturn::count());
        $this->assertSame(2.0, $this->onHand($item));

        $return(2)->assertSessionMissing('error');
        $this->assertSame(1, \App\Models\PurchaseReturn::count());
        $this->assertSame(0.0, $this->onHand($item));
    }

    public function test_block_refuses_voiding_a_bill_whose_goods_were_already_sold(): void
    {
        [, $owner, $client, $warehouse, $item, $bill] = $this->stocked('block', 10);
        $this->sell($owner, $client, $warehouse, $item, 8);

        $this->actingAs($owner)->post(route('app.bills.void', $bill))->assertSessionHas('error');

        $this->assertSame('posted', $bill->fresh()->status);
        $this->assertSame(2.0, $this->onHand($item));
    }

    public function test_an_unsold_bill_still_voids_under_block(): void
    {
        [, $owner, , , $item, $bill] = $this->stocked('block', 10);

        $this->actingAs($owner)->post(route('app.bills.void', $bill))->assertSessionMissing('error');

        $this->assertSame('void', $bill->fresh()->status);
        $this->assertSame(0.0, $this->onHand($item));
    }

    public function test_block_refuses_revoking_an_increase_whose_units_are_gone(): void
    {
        [, $owner, , $warehouse, $item] = $this->stocked('block');
        $this->writeDown($owner, $item, $warehouse, 3, 'increase');          // 8
        $this->writeDown($owner, $item, $warehouse, 6);                      // 2
        $increase = \App\Models\StockAdjustment::where('type', 'increase')->first();

        $this->actingAs($owner)->post(route('app.stock-adjustments.revoke', $increase))->assertSessionHas('error');

        $this->assertSame('recorded', $increase->fresh()->status);
        $this->assertSame(2.0, $this->onHand($item));
    }

    public function test_a_confirmed_sales_order_holds_stock_back_from_a_write_down(): void
    {
        [$company, $owner, $client, $warehouse, $item] = $this->stocked('block');
        $order = \App\Models\SalesOrder::create(['company_id' => $company->id, 'client_id' => $client->id, 'order_number' => 'SO-1', 'order_date' => now(), 'status' => 'confirmed', 'currency' => 'SAR', 'subtotal' => 300, 'vat_total' => 45, 'total' => 345]);
        $order->items()->create(['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 3, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => 45, 'line_total' => 345, 'sort_order' => 0]);

        $this->writeDown($owner, $item, $warehouse, 3)->assertSessionHas('error');   // 5 on hand, 3 promised → 2 free

        $this->writeDown($owner, $item, $warehouse, 2)->assertSessionMissing('error');
        $this->assertSame(3.0, $this->onHand($item));
    }
}
