<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Expense;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A payment voucher settling an accrued expense accepted any amount, and a
 * second voucher after the expense was settled — either leaves Accounts
 * Payable with a phantom debit balance. It is now capped at what is still
 * owed, with vouchers awaiting approval counted.
 */
class ExpensePaymentCapTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(array $companyExtra = []): array
    {
        $company = Company::create(array_merge(['name' => 'Exp Cap Co.', 'slug' => 'ec-'.uniqid(), 'status' => 'active', 'currency' => 'SAR'], $companyExtra));
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 100000]);
        $expense = $this->makeExpense($company);

        return [$company, $owner, $bank, $expense];
    }

    private function makeExpense(Company $company): Expense
    {
        $expense = Expense::create([
            'company_id' => $company->id, 'paid_by_owner' => true, 'vendor_name' => 'Rashid',
            'description' => 'Fuel', 'amount' => 100, 'gross_amount' => 115, 'vat_amount' => 15,
            'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(), 'status' => 'approved',
        ]);
        app(LedgerPostingService::class)->postExpense($expense);

        return $expense;
    }

    private function pay(User $owner, BankAccount $bank, Expense $expense, float $amount): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'manual', 'expense_id' => $expense->id,
            'payee_name' => 'Rashid', 'amount' => $amount, 'date' => now()->toDateString(), 'method' => 'cash',
        ]);
    }

    public function test_paying_more_than_the_expense_is_refused(): void
    {
        [, $owner, $bank, $expense] = $this->setUpAll();

        $this->pay($owner, $bank, $expense, 500)->assertSessionHasErrors('amount');

        $this->assertSame(0, PaymentVoucher::count());
    }

    public function test_the_exact_amount_is_accepted(): void
    {
        [, $owner, $bank, $expense] = $this->setUpAll();

        $this->pay($owner, $bank, $expense, 115)->assertSessionDoesntHaveErrors();

        $this->assertSame(1, PaymentVoucher::count());
        $this->assertTrue($expense->fresh()->isSettled());
    }

    public function test_a_second_voucher_after_the_expense_is_settled_is_refused(): void
    {
        [, $owner, $bank, $expense] = $this->setUpAll();

        $this->pay($owner, $bank, $expense, 115)->assertSessionDoesntHaveErrors();
        $this->pay($owner, $bank, $expense, 100)->assertSessionHasErrors('amount');

        $this->assertSame(1, PaymentVoucher::count());
    }

    public function test_instalments_are_capped_by_the_running_balance(): void
    {
        [, $owner, $bank, $expense] = $this->setUpAll();

        $this->pay($owner, $bank, $expense, 70)->assertSessionDoesntHaveErrors();
        $this->pay($owner, $bank, $expense, 46)->assertSessionHasErrors('amount');   // only 45 left
        $this->pay($owner, $bank, $expense, 45)->assertSessionDoesntHaveErrors();

        $this->assertSame(2, PaymentVoucher::count());
        $this->assertEqualsWithDelta(0.0, $expense->fresh()->remainingToPay(), 0.001);
    }

    public function test_a_voided_voucher_frees_its_amount_again(): void
    {
        [, $owner, $bank, $expense] = $this->setUpAll();

        $this->pay($owner, $bank, $expense, 115)->assertSessionDoesntHaveErrors();
        $voucher = PaymentVoucher::first();
        $this->actingAs($owner)->post(route('app.payment-vouchers.void', $voucher))->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(115.0, $expense->fresh()->remainingToPay(), 0.001);
        $this->pay($owner, $bank, $expense, 115)->assertSessionDoesntHaveErrors();
        $this->assertSame(2, PaymentVoucher::count());
    }

    public function test_editing_a_voucher_cannot_push_it_over_the_balance(): void
    {
        [, $owner, $bank, $expense] = $this->setUpAll();

        $this->pay($owner, $bank, $expense, 50)->assertSessionDoesntHaveErrors();
        $voucher = PaymentVoucher::first();

        $payload = [
            'bank_account_id' => $bank->id, 'party_type' => 'manual', 'expense_id' => $expense->id,
            'payee_name' => 'Rashid', 'date' => now()->toDateString(), 'method' => 'cash',
        ];

        $this->actingAs($owner)->put(route('app.payment-vouchers.update', $voucher), $payload + ['amount' => 200])->assertSessionHasErrors('amount');
        $this->actingAs($owner)->put(route('app.payment-vouchers.update', $voucher), $payload + ['amount' => 115])->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(115.0, (float) $voucher->fresh()->amount, 0.001);
    }

    public function test_two_vouchers_awaiting_approval_cannot_both_claim_the_same_balance(): void
    {
        [, $owner, $bank, $expense] = $this->setUpAll(['payment_voucher_approval_threshold' => 1]);
        $owner = $owner->fresh();

        $this->pay($owner, $bank, $expense, 80)->assertSessionDoesntHaveErrors();
        $this->pay($owner, $bank, $expense, 80)->assertSessionHasErrors('amount');

        $this->assertSame(1, PaymentVoucher::count());
    }

    public function test_another_companys_expense_cannot_be_paid(): void
    {
        [, $owner, $bank] = $this->setUpAll();
        [$otherCompany] = $this->setUpAll();
        $foreign = $this->makeExpense($otherCompany);

        $this->pay($owner, $bank, $foreign, 10)->assertSessionHasErrors('expense_id');

        $this->assertSame(0, PaymentVoucher::count());
    }

    private function paidFromBank(Company $company, BankAccount $bank, array $extra = []): Expense
    {
        $expense = Expense::create($extra + [
            'company_id' => $company->id, 'bank_account_id' => $bank->id, 'vendor_name' => 'Shop', 'description' => 'Paid from bank',
            'amount' => 100, 'gross_amount' => 115, 'vat_amount' => 15, 'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(), 'status' => 'approved',
        ]);
        app(LedgerPostingService::class)->postExpense($expense);

        return $expense;
    }

    public function test_an_expense_paid_from_a_bank_account_cannot_be_paid_again_by_voucher(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        $paid = $this->paidFromBank($company, $bank);

        $this->pay($owner, $bank, $paid, 115)->assertSessionHasErrors('expense_id');

        $this->assertSame(0, \App\Models\PaymentVoucher::count());
    }

    public function test_an_expense_taken_from_an_employee_advance_cannot_be_paid_again_by_voucher(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        $employee = \App\Models\Employee::create(['company_id' => $company->id, 'employee_number' => 'EMP-001', 'full_name' => 'Sami', 'hire_date' => now()->toDateString(), 'status' => 'active']);
        $advance = Expense::create([
            'company_id' => $company->id, 'employee_id' => $employee->id, 'vendor_name' => 'Shop', 'description' => 'From advance',
            'amount' => 100, 'gross_amount' => 115, 'vat_amount' => 15, 'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(), 'status' => 'approved',
        ]);

        $this->pay($owner, $bank, $advance, 115)->assertSessionHasErrors('expense_id');

        $this->assertSame(0, \App\Models\PaymentVoucher::count());
    }

    public function test_an_accrued_expense_is_still_payable_by_voucher(): void
    {
        [, $owner, $bank, $expense] = $this->setUpAll();

        $this->pay($owner, $bank, $expense, 115)->assertSessionDoesntHaveErrors();

        $this->assertSame(1, \App\Models\PaymentVoucher::count());
    }
}
