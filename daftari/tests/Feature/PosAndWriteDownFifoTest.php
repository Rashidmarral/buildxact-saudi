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
use App\Models\PosRegister;
use App\Models\PosShift;
use App\Models\PosSale;
use App\Models\StockAdjustment;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Pos\PosSaleService;
use App\Services\Pos\PosReturnService;

class PosAndWriteDownFifoTest extends TestCase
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

    private function till(Company $company, User $owner, Warehouse $warehouse): PosShift
    {
        $register = PosRegister::create(['company_id' => $company->id, 'name' => 'Till 1', 'warehouse_id' => $warehouse->id, 'is_active' => true]);

        return PosShift::create(['company_id' => $company->id, 'register_id' => $register->id, 'opened_by' => $owner->id, 'opening_cash' => 0, 'opened_at' => now(), 'status' => 'open']);
    }

    private function sellAtTill(PosShift $shift, Item $item, float $qty): PosSale
    {
        return app(PosSaleService::class)->checkout($shift, [['item_id' => $item->id, 'quantity' => $qty, 'unit_price' => 100]], [['method' => 'cash', 'amount' => round($qty * 115, 2)]], null, app(LedgerPostingService::class));
    }

    private function gl(Company $company, string $key): float
    {
        $acct = AccountMapping::resolve($company->id, $key);

        return round((float) JournalEntryLine::withoutGlobalScopes()->where('account_id', $acct->id)->selectRaw('SUM(debit) - SUM(credit) as b')->value('b'), 2);
    }

    private function remaining(Company $company): float
    {
        return round((float) InventoryCostLayer::withoutGlobalScopes()->where('company_id', $company->id)->sum('quantity_remaining'), 4);
    }

    private function twoLayers(): array
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('fifo');
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', '2026-01-02', 10, 20);
        $this->actingAs($owner);

        return [$company, $owner, $warehouse, $item, $this->till($company, $owner, $warehouse)];
    }

    public function test_pos_sales_use_up_the_oldest_layers_and_cost_what_they_cost(): void
    {
        [$company, , , $item, $shift] = $this->twoLayers();

        $this->sellAtTill($shift, $item, 10);   // first layer: 10 x 10
        $this->assertEqualsWithDelta(100.0, $this->gl($company, 'COGS_DEFAULT'), 0.01);
        $this->assertEqualsWithDelta(10.0, $this->remaining($company), 0.001);

        $this->sellAtTill($shift, $item, 10);   // second layer: 10 x 20
        $this->assertEqualsWithDelta(300.0, $this->gl($company, 'COGS_DEFAULT'), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->remaining($company), 0.001);
    }

    public function test_inventory_in_the_ledger_is_zero_once_the_shelf_is_empty(): void
    {
        [$company, , , $item, $shift] = $this->twoLayers();

        $this->sellAtTill($shift, $item, 10);
        $this->sellAtTill($shift, $item, 10);

        $this->assertEqualsWithDelta(0.0, $this->gl($company, 'INVENTORY_ASSET'), 0.01);
    }

    public function test_voiding_a_pos_sale_gives_its_units_back_to_the_layers(): void
    {
        [$company, $owner, , $item, $shift] = $this->twoLayers();
        $sale = $this->sellAtTill($shift, $item, 10);
        $this->assertEqualsWithDelta(10.0, $this->remaining($company), 0.001);

        app(PosSaleService::class)->void($sale->fresh(), 'Customer changed mind', app(LedgerPostingService::class));

        $this->assertEqualsWithDelta(20.0, $this->remaining($company), 0.001);
        $this->assertEqualsWithDelta(200.0 + 100.0, $this->gl($company, 'INVENTORY_ASSET'), 0.01);
        $this->assertEqualsWithDelta(0.0, $this->gl($company, 'COGS_DEFAULT'), 0.01);
    }

    public function test_a_pos_return_puts_the_units_back_as_a_layer_at_the_cost_they_left_at(): void
    {
        [$company, , , $item, $shift] = $this->twoLayers();
        $this->sellAtTill($shift, $item, 10);
        $sale = PosSale::latest('id')->first();
        $line = $sale->items()->first();

        app(PosReturnService::class)->process($sale->fresh(), [$line->id => 4], 'cash', 'Faulty', app(LedgerPostingService::class));

        $this->assertEqualsWithDelta(14.0, $this->remaining($company), 0.001);
        $this->assertEqualsWithDelta(40.0, (float) InventoryCostLayer::withoutGlobalScopes()->whereNotNull('credit_note_id')->selectRaw('SUM(quantity_received * unit_cost) as v')->value('v'), 0.01);
        // Cost of goods sold keeps only the 6 units really sold (6 x 10).
        $this->assertEqualsWithDelta(60.0, $this->gl($company, 'COGS_DEFAULT'), 0.01);
    }

    public function test_a_stock_write_down_uses_up_layers_and_revoking_it_gives_them_back(): void
    {
        [$company, $owner, $warehouse, $item] = $this->twoLayers();

        $this->post(route('app.stock-adjustments.store'), ['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'type' => 'decrease', 'quantity' => 4, 'reason' => 'Damaged'])->assertSessionDoesntHaveErrors();
        $this->assertEqualsWithDelta(16.0, $this->remaining($company), 0.001);
        $this->assertEqualsWithDelta(40.0, $this->gl($company, 'INVENTORY_ADJUSTMENT'), 0.01);

        $adjustment = StockAdjustment::latest('id')->first();
        $this->post(route('app.stock-adjustments.revoke', $adjustment))->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(20.0, $this->remaining($company), 0.001);
        $this->assertEqualsWithDelta(0.0, $this->gl($company, 'INVENTORY_ADJUSTMENT'), 0.01);
    }

    public function test_companies_not_on_fifo_are_untouched(): void
    {
        [$company, $owner, $supplier, , $warehouse, $item] = $this->setUpAll('weighted_average');
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->actingAs($owner);
        $shift = $this->till($company, $owner, $warehouse);

        $this->sellAtTill($shift, $item, 4);

        $this->assertEqualsWithDelta(40.0, $this->gl($company, 'COGS_DEFAULT'), 0.01);
        $this->assertSame(0, \App\Models\InventoryCostConsumption::withoutGlobalScopes()->count());
    }
}
