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

class PurchasePriceVarianceTest extends TestCase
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

    private function inventoryBalance(Company $company): float
    {
        $acct = AccountMapping::resolve($company->id, 'INVENTORY_ASSET');

        return round((float) \App\Models\JournalEntryLine::withoutGlobalScopes()->where('account_id', $acct->id)->selectRaw('SUM(debit) - SUM(credit) as b')->value('b'), 2);
    }

    private function variance(Company $company): float
    {
        $acct = AccountMapping::resolve($company->id, 'PURCHASE_PRICE_VARIANCE');

        return round((float) \App\Models\JournalEntryLine::withoutGlobalScopes()->where('account_id', $acct->id)->selectRaw('SUM(debit) - SUM(credit) as b')->value('b'), 2);
    }

    private function entryFor(Bill $bill): JournalEntry
    {
        return JournalEntry::where('source_type', 'bill')->where('source_id', $bill->id)->firstOrFail();
    }

    public function test_off_by_default_so_a_bill_still_capitalizes_at_the_price_paid(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('standard');   // standard cost 5
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);

        $this->assertSame(100.0, $this->inventoryBalance($company));
        $this->assertSame(0.0, $this->variance($company));
    }

    public function test_a_bill_above_standard_cost_posts_the_difference_to_variance(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('standard');
        $company->update(['inventory_ppv_enabled' => true]);

        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);   // paid 100, standard 50

        $this->assertSame(50.0, $this->inventoryBalance($company));
        $this->assertSame(50.0, $this->variance($company));
        $entry = $this->entryFor($bill);
        $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'), 0.001);
    }

    public function test_a_bill_below_standard_cost_credits_the_variance_account(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('standard');
        $company->update(['inventory_ppv_enabled' => true]);

        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 3);    // paid 30, standard 50

        $this->assertSame(50.0, $this->inventoryBalance($company));
        $this->assertSame(-20.0, $this->variance($company));
        $entry = $this->entryFor($bill);
        $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'), 0.001);
    }

    public function test_the_books_then_agree_with_the_stock_valuation_after_sales(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('standard');
        $company->update(['inventory_ppv_enabled' => true]);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $this->postBill($owner, $supplier, $warehouse, $item, 'B-2', '2026-02-01', 10, 20);
        $this->sell($owner, $client, $warehouse, $item, 5);

        $r = $this->actingAs($owner)->get(route('app.inventory.valuation'));

        $this->assertSame(75.0, (float) $r->viewData('grandTotal'));            // 15 @ 5 standard
        $this->assertSame(75.0, (float) $r->viewData('glBalance'));
        $this->assertSame(200.0, $this->variance($company));                    // (100 - 50) + (200 - 50) paid above standard
        $r->assertDontSee('purchases were made above or below');
    }

    public function test_an_item_with_no_standard_cost_is_booked_at_what_was_paid(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('standard');
        $company->update(['inventory_ppv_enabled' => true]);
        $item->update(['purchase_price' => 0]);

        $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);

        $this->assertSame(100.0, $this->inventoryBalance($company));
        $this->assertSame(0.0, $this->variance($company));
    }

    public function test_the_setting_does_nothing_under_weighted_average_or_fifo(): void
    {
        foreach (['weighted_average', 'fifo'] as $method) {
            [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll($method);
            $company->update(['inventory_ppv_enabled' => true]);
            $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);

            $this->assertSame(100.0, $this->inventoryBalance($company), $method);
            $this->assertSame(0.0, $this->variance($company), $method);
        }
    }

    public function test_a_discounted_bill_still_balances_and_voiding_it_clears_the_variance(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('standard');
        $company->update(['inventory_ppv_enabled' => true]);
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);
        $bill->update(['discount_total' => 20]);
        $this->actingAs($owner)->post(route('app.bills.void', $bill->fresh()))->assertSessionDoesntHaveErrors();

        $this->assertSame(0.0, $this->inventoryBalance($company));
        $this->assertSame(0.0, $this->variance($company));
    }

    public function test_the_setting_saves_from_the_settings_page(): void
    {
        [$company, $owner] = $this->setUpAll('standard');

        $this->actingAs($owner)->get(route('app.settings.index'))->assertOk()->assertSee('Record purchase price variances');
        $this->assertFalse((bool) $company->fresh()->inventory_ppv_enabled);
    }
}
