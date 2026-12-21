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

class BillPaymentCapTest extends TestCase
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

    public function test_a_payment_above_what_is_still_owed_is_refused_and_leaves_nothing_behind(): void
    {
        [$company, $owner, $supplier, $bank, $bill] = $this->fixture();
        $entriesBefore = JournalEntry::count();

        $this->pay($owner, $bill, $supplier, $bank, 100.02)->assertSessionHasErrors('amount');

        $this->assertSame(0, PaymentVoucher::count());
        $this->assertSame(0.0, (float) $bill->fresh()->amount_paid);
        $this->assertSame($entriesBefore, JournalEntry::count());
    }

    public function test_the_exact_balance_is_accepted_and_then_nothing_more_can_be_paid(): void
    {
        [$company, $owner, $supplier, $bank, $bill] = $this->fixture();

        $this->pay($owner, $bill, $supplier, $bank, 100)->assertSessionDoesntHaveErrors();
        $this->assertSame(0.0, $bill->fresh()->balanceDue());

        $this->pay($owner, $bill, $supplier, $bank, 5)->assertSessionHasErrors('amount');
        $this->assertSame(1, PaymentVoucher::count());
    }

    public function test_part_payments_add_up_to_the_balance_and_no_further(): void
    {
        [$company, $owner, $supplier, $bank, $bill] = $this->fixture();

        $this->pay($owner, $bill, $supplier, $bank, 60)->assertSessionDoesntHaveErrors();
        $this->pay($owner, $bill, $supplier, $bank, 40.01)->assertSessionDoesntHaveErrors();   // within the 0.01 rounding allowance
        $this->pay($owner, $bill, $supplier, $bank, 1)->assertSessionHasErrors('amount');
    }

    public function test_the_cap_is_the_balance_after_a_purchase_return(): void
    {
        [$company, $owner, $supplier, $bank, $bill] = $this->fixture();
        $this->issueReturn($owner, $bill, 4, 10);   // 100 - 40 = 60 left

        $this->pay($owner, $bill, $supplier, $bank, 61)->assertSessionHasErrors('amount');
        $this->pay($owner, $bill, $supplier, $bank, 60)->assertSessionDoesntHaveErrors();
        $this->assertSame(0.0, $bill->fresh()->balanceDue());
    }

    public function test_a_voucher_with_no_bill_is_not_capped(): void
    {
        [$company, $owner, $supplier, $bank, $bill] = $this->fixture();

        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => 'Supplier',
            'bank_account_id' => $bank->id, 'date' => '2026-01-03', 'amount' => 5000, 'method' => 'cash',
            'is_supplier_advance' => 1,
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame(1, PaymentVoucher::count());
    }

    public function test_editing_a_voucher_is_capped_but_may_use_its_own_payment(): void
    {
        [$company, $owner, $supplier, $bank, $bill] = $this->fixture();
        $this->pay($owner, $bill, $supplier, $bank, 70)->assertSessionDoesntHaveErrors();
        $voucher = PaymentVoucher::firstOrFail();
        $payload = fn (float $amount) => [
            'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => 'Supplier', 'bill_id' => $bill->id,
            'bank_account_id' => $bank->id, 'date' => '2026-01-03', 'amount' => $amount, 'method' => 'cash',
        ];

        $this->actingAs($owner)->put(route('app.payment-vouchers.update', $voucher), $payload(100))->assertSessionDoesntHaveErrors();
        $this->assertSame(100.0, (float) $bill->fresh()->amount_paid);

        $this->actingAs($owner)->put(route('app.payment-vouchers.update', $voucher->fresh()), $payload(101))->assertSessionHasErrors('amount');
        $this->assertSame(100.0, (float) $bill->fresh()->amount_paid);   // the failed edit rolled back, the old payment is still there
    }

    public function test_a_voucher_waiting_for_approval_is_checked_when_it_is_created_and_again_when_approved(): void
    {
        [$company, $owner, $supplier, $bank, $bill] = $this->fixture();
        $company->update(['payment_voucher_approval_threshold' => 1]);
        $owner = $owner->fresh();   // the logged-in user still holds the company as it was before the threshold
        $approver = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $this->pay($owner, $bill, $supplier, $bank, 150)->assertSessionHasErrors('amount');   // refused up front
        $this->assertSame(0, PaymentVoucher::count());

        $this->pay($owner, $bill, $supplier, $bank, 80)->assertSessionDoesntHaveErrors();
        $this->pay($owner, $bill, $supplier, $bank, 80)->assertSessionDoesntHaveErrors();     // each fits alone, so both wait
        [$first, $second] = [PaymentVoucher::orderBy('id')->first(), PaymentVoucher::orderByDesc('id')->first()];
        $this->assertSame('pending_approval', $first->status);

        $this->actingAs($approver)->post(route('app.payment-vouchers.approve', $first))->assertSessionDoesntHaveErrors();
        $this->actingAs($approver)->post(route('app.payment-vouchers.approve', $second))->assertSessionHasErrors('amount');

        $this->assertSame('pending_approval', $second->fresh()->status);   // still waiting, nothing posted
        $this->assertSame(80.0, (float) $bill->fresh()->amount_paid);
    }

    public function test_another_companys_bill_cannot_be_paid_and_does_not_affect_this_one(): void
    {
        [$company, $owner, $supplier, $bank, $bill] = $this->fixture();
        [$companyB, $ownerB, $supplierB, $bankB, $billB] = $this->fixture();

        $this->pay($ownerB, $billB, $supplierB, $bankB, 100)->assertSessionDoesntHaveErrors();

        $this->pay($owner, $bill, $supplier, $bank, 100)->assertSessionDoesntHaveErrors();
        $this->assertSame(0.0, $bill->fresh()->balanceDue());
    }
}
