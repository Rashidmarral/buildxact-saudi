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
use App\Models\BillPayment;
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

class ForeignCurrencyBillPaymentTest extends TestCase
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

    /** A posted bill of 100 USD booked at 3.75 (375 SAR payable). */
    private function fxBill(): array
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'bank_name' => 'Bank', 'type' => 'bank', 'is_active' => true]);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'is_active' => true, 'sort_order' => 2]);
        $bill = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'FX-1', 'status' => 'draft', 'bill_date' => '2026-01-01', 'subtotal' => 100, 'vat_total' => 0, 'total' => 100, 'currency' => 'USD', 'exchange_rate' => 3.75]);
        BillItem::create(['bill_id' => $bill->id, 'description' => 'Svc', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 100, 'sort_order' => 0]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        return [$company, $owner, $supplier, $bank, $bill->fresh()];
    }

    private function payFx(User $owner, Bill $bill, BankAccount $bank, float $amount, float $rate, array $extra = [])
    {
        return $this->actingAs($owner)->post(route('app.bills.payments.store', $bill), array_merge([
            'amount' => $amount, 'exchange_rate' => $rate, 'paid_at' => '2026-02-01', 'method' => 'bank_transfer', 'bank_account_id' => $bank->id,
        ], $extra));
    }

    /** Net posted balance on an account, debits minus credits. */
    private function net(int $companyId, string $key): float
    {
        $accountId = \App\Models\AccountMapping::where('company_id', $companyId)->where('key', $key)->value('account_id');

        return round((float) JournalEntryLine::where('account_id', $accountId)->sum('debit') - (float) JournalEntryLine::where('account_id', $accountId)->sum('credit'), 2);
    }

    public function test_paying_a_foreign_bill_at_the_booked_rate_settles_it_with_no_exchange_difference(): void
    {
        [$company, $owner, , $bank, $bill] = $this->fxBill();

        $this->payFx($owner, $bill, $bank, 100, 3.75)->assertSessionDoesntHaveErrors();

        $bill = $bill->fresh();
        $this->assertSame('paid', $bill->paymentStatus());
        $this->assertEqualsWithDelta(0.0, $bill->balanceDue(), 0.001);
        $this->assertEqualsWithDelta(0.0, $this->net($company->id, 'FX_GAINS'), 0.001);
        $this->assertEqualsWithDelta(0.0, $this->net($company->id, 'FX_LOSSES'), 0.001);
    }

    public function test_a_payment_at_a_weaker_rate_costs_more_and_posts_an_exchange_loss(): void
    {
        [$company, $owner, , $bank, $bill] = $this->fxBill();

        $this->payFx($owner, $bill, $bank, 100, 3.80)->assertSessionDoesntHaveErrors();   // paid 380 SAR for a 375 SAR payable

        $this->assertEqualsWithDelta(5.0, $this->net($company->id, 'FX_LOSSES'), 0.001);
        $bankAccountId = $bank->fresh()->glAccount()->id;
        $this->assertEqualsWithDelta(-380.0, (float) JournalEntryLine::where('account_id', $bankAccountId)->sum('debit') - (float) JournalEntryLine::where('account_id', $bankAccountId)->sum('credit'), 0.001);
        $this->assertSame('paid', $bill->fresh()->paymentStatus());
    }

    public function test_a_payment_at_a_stronger_rate_posts_an_exchange_gain(): void
    {
        [$company, $owner, , $bank, $bill] = $this->fxBill();

        $this->payFx($owner, $bill, $bank, 100, 3.70)->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(-5.0, $this->net($company->id, 'FX_GAINS'), 0.001);
    }

    public function test_part_payments_add_up_and_the_balance_stays_in_the_bill_currency(): void
    {
        [, $owner, , $bank, $bill] = $this->fxBill();

        $this->payFx($owner, $bill, $bank, 40, 3.75)->assertSessionDoesntHaveErrors();

        $bill = $bill->fresh();
        $this->assertEqualsWithDelta(60.0, $bill->balanceDue(), 0.001);
        $this->assertEqualsWithDelta(225.0, $bill->balanceDueInBase('SAR'), 0.001);
        $this->assertNotSame('paid', $bill->paymentStatus());
    }

    public function test_paying_more_than_is_owed_is_refused(): void
    {
        [, $owner, , $bank, $bill] = $this->fxBill();

        $this->payFx($owner, $bill, $bank, 101, 3.75)->assertSessionHasErrors('amount');

        $this->assertSame(0, BillPayment::count());
    }

    public function test_the_supplier_ledger_account_is_cleared_by_a_full_payment(): void
    {
        [$company, $owner, $supplier, $bank, $bill] = $this->fxBill();
        $payable = $supplier->fresh()->glAccount();
        $balance = fn () => round((float) JournalEntryLine::where('account_id', $payable->id)->sum('credit') - (float) JournalEntryLine::where('account_id', $payable->id)->sum('debit'), 2);
        $this->assertEqualsWithDelta(375.0, $balance(), 0.001);

        $this->payFx($owner, $bill, $bank, 100, 3.80)->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(0.0, $balance(), 0.001);
    }

    public function test_deleting_the_payment_restores_the_bill_and_reverses_the_entry(): void
    {
        [$company, $owner, , $bank, $bill] = $this->fxBill();
        $this->payFx($owner, $bill, $bank, 100, 3.80);
        $payment = BillPayment::first();

        $this->actingAs($owner)->delete(route('app.bills.payments.destroy', [$bill, $payment]))->assertSessionDoesntHaveErrors();

        $bill = $bill->fresh();
        $this->assertSame(0, BillPayment::count());
        $this->assertEqualsWithDelta(100.0, $bill->balanceDue(), 0.001);
        $this->assertEqualsWithDelta(0.0, $this->net($company->id, 'FX_LOSSES'), 0.001);
    }

    public function test_a_voucher_can_no_longer_be_linked_to_a_foreign_bill(): void
    {
        [, $owner, $supplier, $bank, $bill] = $this->fxBill();
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), ['party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => 'S', 'bank_account_id' => $bank->id, 'date' => '2026-01-05', 'amount' => 100, 'method' => 'bank_transfer']);
        $voucher = PaymentVoucher::first();

        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), ['payments' => [$voucher->id => ['amount' => 100]]])->assertSessionHasErrors('payments');

        $this->assertEqualsWithDelta(100.0, $bill->fresh()->balanceDue(), 0.001);
        $this->assertSame(0, BillPayment::count());
    }

    public function test_a_base_currency_bill_still_uses_vouchers_and_refuses_this_route(): void
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll('weighted_average');
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'bank_name' => 'Bank', 'type' => 'bank', 'is_active' => true]);
        $bill = $this->postBill($owner, $supplier, $warehouse, $item, 'B-1', '2026-01-01', 10, 10);

        $this->payFx($owner, $bill, $bank, 100, 1)->assertSessionHasErrors('payment');

        $this->assertSame(0, BillPayment::count());
    }

    public function test_a_payment_above_the_approval_threshold_needs_someone_who_can_approve(): void
    {
        [$company, $owner, , $bank, $bill] = $this->fxBill();
        $company->update(['payment_voucher_approval_threshold' => 100]);
        $clerk = User::factory()->create(['role' => 'staff', 'company_id' => $company->id, 'status' => 'active']);
        $clerk->roles()->attach(\App\Models\Role::create(['company_id' => $company->id, 'name' => 'Buyer', 'slug' => 'buyer-'.uniqid(), 'permissions' => ['purchases']])->id);

        $this->payFx($clerk->fresh(), $bill, $bank, 100, 3.75)->assertSessionHasErrors('amount');   // may record bills, may not approve
        $this->assertSame(0, BillPayment::count());

        $this->payFx($owner->fresh(), $bill, $bank, 100, 3.75)->assertSessionDoesntHaveErrors();
        $this->assertSame(1, BillPayment::count());
    }

    public function test_the_bill_page_offers_the_form_for_a_foreign_bill_only(): void
    {
        [, $owner, , , $bill] = $this->fxBill();

        $this->actingAs($owner)->get(route('app.bills.show', $bill))->assertOk()->assertSee('foreign-payment-panel');
    }

    public function test_another_companys_bank_account_is_refused(): void
    {
        [$company, $owner, , , $bill] = $this->fxBill();
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $theirs = BankAccount::create(['company_id' => $other->id, 'name' => 'Theirs', 'bank_name' => 'Bank', 'type' => 'bank', 'is_active' => true]);

        $this->payFx($owner, $bill, $theirs, 100, 3.75)->assertSessionHasErrors('bank_account_id');

        $this->assertSame(0, BillPayment::count());
    }
}
