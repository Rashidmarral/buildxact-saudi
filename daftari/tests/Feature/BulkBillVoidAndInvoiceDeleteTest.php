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

class BulkBillVoidAndInvoiceDeleteTest extends TestCase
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

    public function test_bulk_void_counts_only_the_bills_it_really_voided_and_names_the_refused_one(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'bank_name' => 'Bank', 'type' => 'bank', 'is_active' => true]);
        $paid = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->payVoucher($owner, $supplier, $bank, $paid, 40);
        $free = $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', '2026-01-02', 5, 10);

        $response = $this->actingAs($owner)->post(route('app.bills.bulk-void'), ['ids' => [$paid->id, $free->id]]);

        $this->assertSame('posted', $paid->fresh()->status);
        $this->assertSame('void', $free->fresh()->status);
        $this->assertStringContainsString('1 voided, 1 skipped', session('status'));
        $this->assertStringNotContainsString('2 bill(s) voided', session('status'));
        $response->assertSessionHasErrors('bills');
        $this->assertStringContainsString('B-1', session('errors')->first('bills'));
        $this->assertStringNotContainsString('B-2', session('errors')->first('bills'));
        $this->assertCount(1, session('errors')->all(), 'void()\'s own error must not pile on top');
    }

    public function test_bulk_void_of_unpaid_bills_is_unchanged(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $a = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $b = $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', '2026-01-02', 5, 10);

        $this->actingAs($owner)->post(route('app.bills.bulk-void'), ['ids' => [$a->id, $b->id]])->assertSessionDoesntHaveErrors();

        $this->assertSame('2 bill(s) voided.', session('status'));
        $this->assertSame(['void', 'void'], [$a->fresh()->status, $b->fresh()->status]);
    }

    public function test_bulk_deleting_draft_invoices_is_logged_like_a_single_delete(): void
    {
        [$company, $owner, , $client] = $this->setUpAll('weighted_average');
        $make = fn (string $n) => Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => $n, 'type' => 'standard', 'status' => 'draft',
            'issue_date' => now(), 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'currency' => 'SAR',
        ]);
        $a = $make('INV-A');
        $b = $make('INV-B');

        $this->actingAs($owner)->post(route('app.invoices.bulk-destroy'), ['ids' => [$a->id, $b->id]])->assertSessionDoesntHaveErrors();

        $this->assertSame(0, Invoice::count());
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'action' => 'invoice.delete', 'description' => 'Deleted draft invoice INV-A']);
        $this->assertDatabaseHas('audit_logs', ['company_id' => $company->id, 'action' => 'invoice.delete', 'description' => 'Deleted draft invoice INV-B']);
    }
}
