<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\BankAccount;
use App\Models\Currency;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Services\Accounting\LedgerPostingService;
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

class SupplierAdvanceRefundLinkTest extends TestCase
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

    private function bank(Company $company): BankAccount
    {
        return BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'bank_name' => 'Bank', 'type' => 'bank', 'is_active' => true]);
    }

    private function advance(User $owner, $supplier, BankAccount $bank, float $amount): PaymentVoucher
    {
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => $supplier->name,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'is_supplier_advance' => '1',
        ])->assertSessionHasNoErrors();

        return PaymentVoucher::where('is_supplier_advance', true)->latest('id')->firstOrFail();
    }

    private function supplierRefund(User $owner, $supplier, BankAccount $bank, float $amount, ?PaymentVoucher $advance = null)
    {
        return $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payer_name' => $supplier->name,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'is_supplier_refund' => '1',
            'refunded_advance_id' => $advance?->id,
        ]);
    }

    private function link($bill, PaymentVoucher $advance, float $amount)
    {
        return $this->post(route('app.bills.link-payment', $bill), ['payments' => [$advance->id => ['amount' => $amount]]]);
    }

    public function test_an_advance_the_supplier_paid_back_can_no_longer_be_linked_to_a_bill(): void
    {
        [$company, $owner, $supplier, , $warehouse, $item] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $advance = $this->advance($owner, $supplier, $bank, 600);
        $this->supplierRefund($owner, $supplier, $bank, 600, $advance)->assertSessionHasNoErrors();
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 60, 10);   // 600

        $this->link($bill, $advance, 600)->assertSessionHasErrors('payments');

        $this->assertEqualsWithDelta(0.0, $advance->fresh()->advanceRemaining(), 0.001);
        $this->assertEqualsWithDelta(600.0, $bill->fresh()->balanceDue(), 0.001);   // the 600 the supplier ledger says is owed
    }

    public function test_an_advance_has_to_be_named_to_be_paid_back(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $this->advance($owner, $supplier, $bank, 600);

        $this->supplierRefund($owner, $supplier, $bank, 600)->assertSessionHasErrors('amount');

        $this->assertSame(0, ReceiptVoucher::count());
    }

    public function test_an_advance_refund_cannot_exceed_what_is_still_available_on_it(): void
    {
        [$company, $owner, $supplier, , $warehouse, $item] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $advance = $this->advance($owner, $supplier, $bank, 600);
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 60, 10);
        $this->link($bill, $advance, 100)->assertSessionHasNoErrors();

        $this->supplierRefund($owner, $supplier, $bank, 501, $advance)->assertSessionHasErrors('amount');
        $this->supplierRefund($owner, $supplier, $bank, 500, $advance)->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0.0, $advance->fresh()->advanceRemaining(), 0.001);
    }

    public function test_part_paying_back_leaves_the_rest_to_link(): void
    {
        [$company, $owner, $supplier, , $warehouse, $item] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $advance = $this->advance($owner, $supplier, $bank, 600);
        $this->supplierRefund($owner, $supplier, $bank, 200, $advance)->assertSessionHasNoErrors();
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 60, 10);

        $this->link($bill, $advance, 600);   // only 400 is left to claim

        $this->assertEqualsWithDelta(200.0, $bill->fresh()->balanceDue(), 0.001);
    }

    public function test_another_suppliers_advance_cannot_be_named(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $other = Supplier::create(['company_id' => $company->id, 'name' => 'Other Co', 'type' => 'company']);
        $theirs = $this->advance($owner, $other, $bank, 600);

        $this->supplierRefund($owner, $supplier, $bank, 100, $theirs)->assertSessionHasErrors('refunded_advance_id');

        $this->assertSame(0, ReceiptVoucher::count());
    }

    public function test_voiding_the_refund_gives_the_advance_back(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $advance = $this->advance($owner, $supplier, $bank, 600);
        $this->supplierRefund($owner, $supplier, $bank, 600, $advance);
        $refund = ReceiptVoucher::firstOrFail();
        $this->assertEqualsWithDelta(0.0, $supplier->fresh()->advancesUnapplied(), 0.001);

        $this->actingAs($owner)->post(route('app.receipt-vouchers.void', $refund))->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(600.0, $advance->fresh()->advanceRemaining(), 0.001);
        $this->assertEqualsWithDelta(600.0, $supplier->fresh()->advancesUnapplied(), 0.001);
    }

    public function test_an_advance_that_was_paid_back_cannot_be_voided_or_lowered(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $advance = $this->advance($owner, $supplier, $bank, 600);
        $this->supplierRefund($owner, $supplier, $bank, 400, $advance)->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('app.payment-vouchers.void', $advance));
        $this->assertSame('issued', $advance->fresh()->status);

        $this->put(route('app.payment-vouchers.update', $advance), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => $supplier->name,
            'date' => now()->toDateString(), 'amount' => 300, 'method' => 'cash',
        ])->assertSessionHasErrors('amount');
        $this->assertEqualsWithDelta(600.0, (float) $advance->fresh()->amount, 0.001);
    }

    public function test_a_refund_waiting_for_approval_already_holds_its_share_of_the_advance(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $advance = $this->advance($owner, $supplier, $bank, 600);
        $company->update(['receipt_voucher_approval_threshold' => 100]);

        $this->supplierRefund($owner->fresh(), $supplier, $bank, 400, $advance)->assertSessionHasNoErrors();
        $this->assertSame('pending_approval', ReceiptVoucher::firstOrFail()->status);

        $this->supplierRefund($owner->fresh(), $supplier, $bank, 300, $advance)->assertSessionHasErrors('amount');   // only 200 left
        $this->assertEqualsWithDelta(200.0, $advance->fresh()->advanceRemaining(), 0.001);
    }

    public function test_advances_and_other_money_owed_are_paid_back_from_separate_pools(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $advance = $this->advance($owner, $supplier, $bank, 600);
        // 200 the supplier owes that is not an advance (an overpayment, say).
        app(LedgerPostingService::class)->post($company, 'test_owed', $supplier->id, 'Owed', now(), [
            ['account_id' => $supplier->fresh()->glAccount()->id, 'debit' => 200],
            ['account_id' => $bank->glAccount()->id, 'credit' => 200],
        ]);

        $this->supplierRefund($owner, $supplier, $bank, 201)->assertSessionHasErrors('amount');
        $this->supplierRefund($owner, $supplier, $bank, 200)->assertSessionHasNoErrors();
        $this->supplierRefund($owner, $supplier, $bank, 1)->assertSessionHasErrors('amount');
        $this->supplierRefund($owner, $supplier, $bank, 600, $advance)->assertSessionHasNoErrors();
    }

    public function test_editing_an_advance_refund_keeps_its_link_and_checks_the_new_amount(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $advance = $this->advance($owner, $supplier, $bank, 600);
        $this->supplierRefund($owner, $supplier, $bank, 300, $advance)->assertSessionHasNoErrors();
        $refund = ReceiptVoucher::firstOrFail();

        $edit = fn (float $amount) => $this->actingAs($owner)->put(route('app.receipt-vouchers.update', $refund), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payer_name' => $supplier->name,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'refunded_advance_id' => $advance->id,
        ]);

        $edit(700)->assertSessionHasErrors('amount');
        $edit(600)->assertSessionHasNoErrors();

        $this->assertSame($advance->id, $refund->fresh()->refunded_advance_id);
        $this->assertEqualsWithDelta(0.0, $advance->fresh()->advanceRemaining(), 0.001);
    }

    public function test_the_refund_form_offers_the_suppliers_open_advances_on_create_and_edit(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll('weighted_average');
        $bank = $this->bank($company);
        $advance = $this->advance($owner, $supplier, $bank, 600);

        $this->actingAs($owner)->get(route('app.receipt-vouchers.create'))->assertOk()
            ->assertSee('refunded_advance_id')->assertSee($advance->voucher_number)->assertSee('600.00');

        $this->supplierRefund($owner, $supplier, $bank, 600, $advance)->assertSessionHasNoErrors();
        $refund = ReceiptVoucher::firstOrFail();

        // The fully returned advance is no longer offered for a new refund, but the voucher being edited keeps it.
        $this->get(route('app.receipt-vouchers.create'))->assertOk()->assertDontSee($advance->voucher_number);
        $this->get(route('app.receipt-vouchers.edit', $refund))->assertOk()->assertSee($advance->voucher_number);
    }
}
