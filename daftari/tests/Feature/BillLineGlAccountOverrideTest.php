<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Company;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Add a GL Account dropdown to the Bill screen so you can select Fixed
 * Assets directly when creating the item" — before this, every
 * non-tracked-inventory bill line posted entirely to the single global
 * Default Operating Expenses account (LedgerPostingService::
 * postBillPosted()), with no way to route a specific line (e.g. a laptop
 * bought on a supplier bill) straight to Fixed Assets instead. Adds a
 * per-line BillItem::account_id override, mirroring Expense::account_id.
 */
class BillLineGlAccountOverrideTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Capex Co.', 'slug' => 'capex-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_the_create_bill_screen_offers_a_gl_account_dropdown_with_fixed_assets(): void
    {
        $owner = $this->makeOwner();
        Supplier::create(['company_id' => $owner->company_id, 'name' => 'Office Supplier']);

        // GL_ACCOUNTS ships as JSON inside a <script> block (options are
        // built client-side in addRow()), so the label is unicode-escaped
        // rather than appearing as literal "1500 — Fixed Assets" text.
        $this->actingAs($owner)->get(route('app.bills.create'))
            ->assertOk()
            ->assertSee('GL Account')
            ->assertSee('1500 \\\\u2014 Fixed Assets', false);
    }

    public function test_a_bill_line_can_be_saved_with_an_explicit_gl_account_override(): void
    {
        $owner = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Office Supplier']);
        $fixedAssets = Account::where('company_id', $owner->company_id)->where('code', '1500')->firstOrFail();

        $response = $this->actingAs($owner)->post(route('app.bills.store'), [
            'supplier_id' => $supplier->id,
            'bill_date' => now()->toDateString(),
            'items' => [
                ['description' => 'Office laptop', 'quantity' => 1, 'unit_price' => 5000, 'vat_rate' => 15, 'account_id' => $fixedAssets->id],
            ],
        ]);

        $response->assertSessionDoesntHaveErrors();
        $bill = Bill::latest('id')->first();
        $this->assertSame($fixedAssets->id, $bill->items->first()->account_id);
    }

    public function test_posting_a_bill_with_a_fixed_assets_override_debits_fixed_assets_not_operating_expenses(): void
    {
        $owner = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Office Supplier']);
        $fixedAssets = Account::where('company_id', $owner->company_id)->where('code', '1500')->firstOrFail();
        $expenseAccount = Account::where('company_id', $owner->company_id)->where('code', '5100')->firstOrFail();

        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id,
            'bill_number' => 'BILL-FA-1', 'status' => 'draft', 'bill_date' => now()->toDateString(),
            'subtotal' => 5000, 'vat_total' => 750, 'total' => 5750,
        ]);
        BillItem::create([
            'bill_id' => $bill->id, 'description' => 'Office laptop', 'account_id' => $fixedAssets->id,
            'quantity' => 1, 'unit_price' => 5000, 'vat_rate' => 15, 'vat_amount' => 750, 'line_total' => 5750,
        ]);

        $response = $this->actingAs($owner)->post(route('app.bills.post', $bill));
        $response->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('source_type', 'bill')->where('source_id', $bill->id)->firstOrFail();
        $entry->load('lines');

        $fixedAssetsLine = $entry->lines->firstWhere('account_id', $fixedAssets->id);
        $this->assertNotNull($fixedAssetsLine, 'The Fixed Assets override account must receive a debit line.');
        $this->assertEqualsWithDelta(5000.0, (float) $fixedAssetsLine->debit, 0.01);

        $expenseLine = $entry->lines->firstWhere('account_id', $expenseAccount->id);
        $this->assertNull($expenseLine, 'Default Operating Expenses must not receive anything once every line is overridden elsewhere.');
    }

    public function test_a_bill_mixing_an_overridden_line_and_a_default_line_splits_the_discount_across_both(): void
    {
        $owner = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Office Supplier']);
        $fixedAssets = Account::where('company_id', $owner->company_id)->where('code', '1500')->firstOrFail();

        // 8,000 of Fixed Assets + 2,000 of ordinary expense = 10,000
        // subtotal, with a flat 1,000 discount — the discount must land
        // 80/20 across the two buckets (800 off Fixed Assets, 200 off the
        // expense line) so the two debits plus VAT still balance against
        // Accounts Payable.
        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id,
            'bill_number' => 'BILL-FA-2', 'status' => 'draft', 'bill_date' => now()->toDateString(),
            'subtotal' => 10000, 'discount_total' => 1000, 'vat_total' => 1350, 'total' => 10350,
        ]);
        BillItem::create([
            'bill_id' => $bill->id, 'description' => 'Equipment', 'account_id' => $fixedAssets->id,
            'quantity' => 1, 'unit_price' => 8000, 'vat_rate' => 15, 'vat_amount' => 1200, 'line_total' => 9200,
        ]);
        BillItem::create([
            'bill_id' => $bill->id, 'description' => 'Supplies', 'account_id' => null,
            'quantity' => 1, 'unit_price' => 2000, 'vat_rate' => 15, 'vat_amount' => 300, 'line_total' => 2300,
        ]);

        $response = $this->actingAs($owner)->post(route('app.bills.post', $bill));
        $response->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('source_type', 'bill')->where('source_id', $bill->id)->firstOrFail();
        $entry->load('lines');

        $fixedAssetsLine = $entry->lines->firstWhere('account_id', $fixedAssets->id);
        $this->assertEqualsWithDelta(7200.0, (float) $fixedAssetsLine->debit, 0.01);

        $totalDebits = (float) $entry->lines->sum('debit');
        $totalCredits = (float) $entry->lines->sum('credit');
        $this->assertEqualsWithDelta($totalCredits, $totalDebits, 0.01, 'The entry must balance.');
        $this->assertEqualsWithDelta(10350.0, $totalCredits, 0.01);
    }

    public function test_a_tracked_inventory_line_still_capitalizes_to_inventory_even_with_a_gl_account_override(): void
    {
        $owner = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Office Supplier']);
        $fixedAssets = Account::where('company_id', $owner->company_id)->where('code', '1500')->firstOrFail();
        $item = Item::create(['company_id' => $owner->company_id, 'name' => 'Widget', 'track_inventory' => true, 'purchase_price' => 10]);
        $inventoryAsset = Account::where('company_id', $owner->company_id)->where('code', '1400')->firstOrFail();

        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id,
            'bill_number' => 'BILL-FA-3', 'status' => 'draft', 'bill_date' => now()->toDateString(),
            'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);
        BillItem::create([
            'bill_id' => $bill->id, 'item_id' => $item->id, 'account_id' => $fixedAssets->id, 'description' => 'Widget',
            'quantity' => 10, 'unit_price' => 10, 'vat_rate' => 15, 'vat_amount' => 15, 'line_total' => 115,
        ]);

        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('source_type', 'bill')->where('source_id', $bill->id)->firstOrFail();
        $entry->load('lines');

        $this->assertNull($entry->lines->firstWhere('account_id', $fixedAssets->id), 'A tracked-inventory line must capitalize to Inventory, ignoring any GL Account override.');
        $inventoryLine = $entry->lines->firstWhere('account_id', $inventoryAsset->id);
        $this->assertNotNull($inventoryLine);
        $this->assertEqualsWithDelta(100.0, (float) $inventoryLine->debit, 0.01);
    }
}
