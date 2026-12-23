<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Services\Accounting\LedgerPostingService;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefundLimitTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'Ref Co.', 'slug' => 'ref-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Cli Co', 'client_code' => 'C1']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Sup Co', 'type' => 'company']);

        return [$company, $owner, $bank, $client, $supplier];
    }

    /** Put credit on a customer's ledger account the way an overpayment or credit note would. */
    private function giveCustomerCredit(Company $company, Client $client, BankAccount $bank, float $amount): void
    {
        app(LedgerPostingService::class)->post($company, 'test_credit', $client->id, 'Credit', now(), [
            ['account_id' => $bank->glAccount()->id, 'debit' => $amount],
            ['account_id' => $client->glAccount()->id, 'credit' => $amount],
        ]);
    }

    /** Make a supplier owe us, the way an overpayment or a purchase return would. */
    private function makeSupplierOweUs(Company $company, Supplier $supplier, BankAccount $bank, float $amount): void
    {
        app(LedgerPostingService::class)->post($company, 'test_debit', $supplier->id, 'Debit', now(), [
            ['account_id' => $supplier->glAccount()->id, 'debit' => $amount],
            ['account_id' => $bank->glAccount()->id, 'credit' => $amount],
        ]);
    }

    private function refund(User $owner, BankAccount $bank, Client $client, float $amount)
    {
        return $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payee_name' => $client->name,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'is_customer_refund' => '1',
        ]);
    }

    private function supplierRefund(User $owner, BankAccount $bank, Supplier $supplier, float $amount)
    {
        return $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payer_name' => $supplier->name,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'is_supplier_refund' => '1',
        ]);
    }

    public function test_a_refund_to_a_customer_with_no_credit_is_refused(): void
    {
        [, $owner, $bank, $client] = $this->setUpAll();

        $this->refund($owner, $bank, $client, 500)->assertSessionHasErrors('amount');

        $this->assertSame(0, PaymentVoucher::count());
    }

    public function test_a_refund_within_the_credit_goes_through_and_one_over_it_does_not(): void
    {
        [$company, $owner, $bank, $client] = $this->setUpAll();
        $this->giveCustomerCredit($company, $client, $bank, 300);

        $this->refund($owner, $bank, $client, 300.01 + 0.99)->assertSessionHasErrors('amount');   // 301
        $this->refund($owner, $bank, $client, 300)->assertSessionHasNoErrors();

        $this->assertSame(1, PaymentVoucher::count());
    }

    public function test_part_refunds_use_up_the_credit(): void
    {
        [$company, $owner, $bank, $client] = $this->setUpAll();
        $this->giveCustomerCredit($company, $client, $bank, 300);

        $this->refund($owner, $bank, $client, 200)->assertSessionHasNoErrors();
        $this->refund($owner, $bank, $client, 150)->assertSessionHasErrors('amount');
        $this->refund($owner, $bank, $client, 100)->assertSessionHasNoErrors();

        $this->assertSame(2, PaymentVoucher::count());
    }

    public function test_another_customers_credit_does_not_count(): void
    {
        [$company, $owner, $bank, $client] = $this->setUpAll();
        $other = Client::create(['company_id' => $company->id, 'name' => 'Other', 'client_code' => 'C2']);
        $this->giveCustomerCredit($company, $other, $bank, 1000);

        $this->refund($owner, $bank, $client, 100)->assertSessionHasErrors('amount');
    }

    public function test_an_unpaid_invoice_is_not_credit(): void
    {
        [$company, $owner, $bank, $client] = $this->setUpAll();
        // The customer owes us 300 — the opposite of holding credit.
        app(LedgerPostingService::class)->post($company, 'test_owed', $client->id, 'Owed', now(), [
            ['account_id' => $client->glAccount()->id, 'debit' => 300],
            ['account_id' => $bank->glAccount()->id, 'credit' => 300],
        ]);

        $this->refund($owner, $bank, $client, 50)->assertSessionHasErrors('amount');
    }

    public function test_a_real_customer_deposit_is_refundable_up_to_its_amount(): void
    {
        [, $owner, $bank, $client] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payer_name' => 'Cli Co',
            'date' => now()->toDateString(), 'amount' => '400', 'method' => 'cash', 'is_customer_deposit' => '1',
        ])->assertSessionHasNoErrors();

        // A deposit is handed back by naming it on the refund, not by drawing on credit.
        $this->refund($owner, $bank, $client, 400)->assertSessionHasErrors('amount');
        $deposit = ReceiptVoucher::where('is_customer_deposit', true)->firstOrFail();
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payee_name' => $client->name,
            'date' => now()->toDateString(), 'amount' => 401, 'method' => 'cash', 'is_customer_refund' => '1', 'refunded_deposit_id' => $deposit->id,
        ])->assertSessionHasErrors('amount');
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payee_name' => $client->name,
            'date' => now()->toDateString(), 'amount' => 400, 'method' => 'cash', 'is_customer_refund' => '1', 'refunded_deposit_id' => $deposit->id,
        ])->assertSessionHasNoErrors();
    }

    public function test_a_refund_waiting_for_approval_already_uses_up_the_credit(): void
    {
        [$company, $owner, $bank, $client] = $this->setUpAll();
        $company->update(['payment_voucher_approval_threshold' => 100]);
        $this->giveCustomerCredit($company, $client, $bank, 300);

        $this->refund($owner->fresh(), $bank, $client, 200)->assertSessionHasNoErrors();
        $this->assertSame('pending_approval', PaymentVoucher::firstOrFail()->status);

        $this->refund($owner->fresh(), $bank, $client, 150)->assertSessionHasErrors('amount');   // only 100 left
        $this->assertSame(1, PaymentVoucher::count());
    }

    public function test_editing_a_refund_checks_the_new_amount_against_the_credit_it_does_not_already_use(): void
    {
        [$company, $owner, $bank, $client] = $this->setUpAll();
        $this->giveCustomerCredit($company, $client, $bank, 300);
        $this->refund($owner, $bank, $client, 300)->assertSessionHasNoErrors();
        $voucher = PaymentVoucher::firstOrFail();

        $edit = fn (float $amount) => $this->actingAs($owner)->put(route('app.payment-vouchers.update', $voucher), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payee_name' => 'Cli Co',
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash',
        ]);

        $edit(350)->assertSessionHasErrors('amount');
        $this->assertEqualsWithDelta(300.0, (float) $voucher->fresh()->amount, 0.001);
        $edit(250)->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(250.0, (float) $voucher->fresh()->amount, 0.001);
    }

    public function test_a_refund_from_a_supplier_that_owes_nothing_is_refused(): void
    {
        [, $owner, $bank, , $supplier] = $this->setUpAll();

        $this->supplierRefund($owner, $bank, $supplier, 250)->assertSessionHasErrors('amount');

        $this->assertSame(0, ReceiptVoucher::count());
    }

    public function test_a_supplier_refund_is_limited_to_what_the_supplier_owes(): void
    {
        [$company, $owner, $bank, , $supplier] = $this->setUpAll();
        $this->makeSupplierOweUs($company, $supplier, $bank, 300);

        $this->supplierRefund($owner, $bank, $supplier, 301)->assertSessionHasErrors('amount');
        $this->supplierRefund($owner, $bank, $supplier, 300)->assertSessionHasNoErrors();
        $this->supplierRefund($owner, $bank, $supplier, 1)->assertSessionHasErrors('amount');

        $this->assertSame(1, ReceiptVoucher::count());
    }
}
