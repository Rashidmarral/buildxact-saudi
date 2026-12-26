<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Vouchers: Update the UI to use standard terminology. Change
 * 'Financial Account' to 'Credit Account (Money Out)' and 'Counter
 * Account' to 'Debit Account'. Allow system accounts (like Accounts
 * Payable) to be selected in the dropdowns." Applied in the direction
 * that's actually correct for each voucher: a Payment Voucher credits
 * its bank/cash account and (usually) debits Accounts Payable — "money
 * out" — while a Receipt Voucher is the mirror image (it debits the
 * bank/cash account — "money in" — and credits the counterpart), so its
 * two labels are the opposite pairing.
 *
 * The "allow system accounts" half was already true going in — the
 * counter-account dropdown and its validation never excluded is_system
 * accounts — these tests lock that in as a regression guard alongside
 * the label rename.
 */
class VoucherAccountTerminologyTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_the_payment_voucher_form_shows_the_money_out_labels(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $this->actingAs($owner)->get(route('app.payment-vouchers.create'))
            ->assertOk()
            ->assertSee(__('Credit Account (Money Out)'))
            ->assertSee(__('Debit Account (optional)'))
            ->assertDontSee(__('Financial account'))
            ->assertDontSee(__('Counter account (optional)'));
    }

    public function test_the_receipt_voucher_form_shows_the_money_in_labels(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $this->actingAs($owner)->get(route('app.receipt-vouchers.create'))
            ->assertOk()
            ->assertSee(__('Debit Account (Money In)'))
            ->assertSee(__('Credit Account (optional)'))
            ->assertDontSee(__('Financial account'))
            ->assertDontSee(__('Counter account (optional)'));
    }

    public function test_accounts_payable_is_selectable_as_a_payment_vouchers_debit_account(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $accountsPayable = AccountMapping::resolve($company->id, 'ACCOUNTS_PAYABLE');
        $this->assertTrue($accountsPayable->is_system);

        $this->actingAs($owner)->get(route('app.payment-vouchers.create'))
            ->assertOk()->assertSee($accountsPayable->label());

        $response = $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => $supplier->name,
            'bank_account_id' => $bank->id, 'counter_account_id' => $accountsPayable->id,
            'date' => now()->toDateString(), 'amount' => 500, 'method' => 'bank_transfer',
        ]);

        $response->assertSessionDoesntHaveErrors();
        $voucher = PaymentVoucher::first();
        $this->assertSame($accountsPayable->id, $voucher->counter_account_id);
        $entry = JournalEntry::where('source_type', 'payment_voucher')->where('source_id', $voucher->id)->first();
        $this->assertEqualsWithDelta(500, $entry->lines->where('account_id', $accountsPayable->id)->sum('debit'), 0.01);
    }

    public function test_accounts_receivable_is_selectable_as_a_receipt_vouchers_credit_account(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $accountsReceivable = AccountMapping::resolve($company->id, 'ACCOUNTS_RECEIVABLE');
        $this->assertTrue($accountsReceivable->is_system);

        $this->actingAs($owner)->get(route('app.receipt-vouchers.create'))
            ->assertOk()->assertSee($accountsReceivable->label());

        $response = $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'party_type' => 'manual', 'payer_name' => 'Walk-in', 'bank_account_id' => $bank->id,
            'counter_account_id' => $accountsReceivable->id, 'date' => now()->toDateString(),
            'amount' => 500, 'method' => 'bank_transfer',
        ]);

        $response->assertSessionDoesntHaveErrors();
        $voucher = ReceiptVoucher::first();
        $this->assertSame($accountsReceivable->id, $voucher->counter_account_id);
        $entry = JournalEntry::where('source_type', 'receipt_voucher')->where('source_id', $voucher->id)->first();
        $this->assertEqualsWithDelta(500, $entry->lines->where('account_id', $accountsReceivable->id)->sum('credit'), 0.01);
    }
}
