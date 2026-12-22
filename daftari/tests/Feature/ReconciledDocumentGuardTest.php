<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Expense;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\ReceiptVoucher;
use App\Models\BankTransfer;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A payment voucher settling an accrued expense accepted any amount, and a
 * second voucher after the expense was settled — either leaves Accounts
 * Payable with a phantom debit balance. It is now capped at what is still
 * owed, with vouchers awaiting approval counted.
 */
class ReconciledDocumentGuardTest extends TestCase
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

    private function reconcile(Company $company, User $owner, BankAccount $bank, string $type, int $id, string $status = 'completed'): BankStatementLine
    {
        $rec = BankReconciliation::create(['company_id' => $company->id, 'bank_account_id' => $bank->id, 'statement_date' => now()->toDateString(), 'statement_ending_balance' => 0, 'status' => $status, 'created_by' => $owner->id]);

        return BankStatementLine::create(['company_id' => $company->id, 'bank_reconciliation_id' => $rec->id, 'date' => now()->toDateString(), 'description' => 'Line', 'amount' => -115, 'matched_type' => $type, 'matched_id' => $id]);
    }

    private function paid(): array
    {
        [$company, $owner, $bank, $expense] = $this->setUpAll();
        $this->pay($owner, $bank, $expense, 115)->assertSessionDoesntHaveErrors();

        return [$company, $owner, $bank, $expense, PaymentVoucher::first()];
    }

    public function test_a_voucher_in_a_completed_reconciliation_cannot_be_voided(): void
    {
        [$company, $owner, $bank, , $voucher] = $this->paid();
        $line = $this->reconcile($company, $owner, $bank, 'payment_voucher', $voucher->id);

        $this->actingAs($owner)->post(route('app.payment-vouchers.void', $voucher))->assertSessionHasErrors('voucher');

        $this->assertNotSame('void', $voucher->fresh()->status);
        $this->assertSame($voucher->id, (int) $line->fresh()->matched_id);
    }

    public function test_after_the_reconciliation_is_reopened_the_void_goes_through_and_the_line_is_released(): void
    {
        [$company, $owner, $bank, , $voucher] = $this->paid();
        $line = $this->reconcile($company, $owner, $bank, 'payment_voucher', $voucher->id, 'in_progress');

        $this->actingAs($owner)->post(route('app.payment-vouchers.void', $voucher))->assertSessionDoesntHaveErrors();

        $this->assertSame('void', $voucher->fresh()->status);
        $this->assertNull($line->fresh()->matched_type);
    }

    public function test_an_unmatched_voucher_voids_as_before(): void
    {
        [, $owner, , , $voucher] = $this->paid();

        $this->actingAs($owner)->post(route('app.payment-vouchers.void', $voucher))->assertSessionDoesntHaveErrors();

        $this->assertSame('void', $voucher->fresh()->status);
    }

    public function test_changing_the_amount_of_a_reconciled_voucher_is_refused_but_a_note_is_not(): void
    {
        [$company, $owner, $bank, $expense, $voucher] = $this->paid();
        $this->reconcile($company, $owner, $bank, 'payment_voucher', $voucher->id);
        $payload = [
            'bank_account_id' => $bank->id, 'party_type' => 'manual', 'expense_id' => $expense->id,
            'payee_name' => 'Rashid', 'date' => now()->toDateString(), 'method' => 'cash',
        ];

        $this->actingAs($owner)->put(route('app.payment-vouchers.update', $voucher), $payload + ['amount' => 100])->assertSessionHasErrors('voucher');
        $this->assertEqualsWithDelta(115.0, (float) $voucher->fresh()->amount, 0.001);

        $this->actingAs($owner)->put(route('app.payment-vouchers.update', $voucher), $payload + ['amount' => 115, 'notes' => 'Receipt filed'])->assertSessionDoesntHaveErrors();
        $this->assertSame('Receipt filed', $voucher->fresh()->notes);
    }

    public function test_a_receipt_voucher_in_a_completed_reconciliation_cannot_be_voided(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'manual', 'payer_name' => 'Walk-in', 'amount' => 115, 'date' => now()->toDateString(), 'method' => 'cash',
        ])->assertSessionDoesntHaveErrors();
        $receipt = ReceiptVoucher::first();
        $this->reconcile($company, $owner, $bank, 'receipt_voucher', $receipt->id);

        $this->actingAs($owner)->post(route('app.receipt-vouchers.void', $receipt))->assertSessionHasErrors('voucher');

        $this->assertNotSame('void', $receipt->fresh()->status);
    }

    public function test_a_bank_transfer_in_a_completed_reconciliation_cannot_be_voided(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        $other = BankAccount::create(['company_id' => $company->id, 'name' => 'Second', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 0]);
        $this->actingAs($owner)->post(route('app.bank-transfers.store'), [
            'from_bank_account_id' => $bank->id, 'to_bank_account_id' => $other->id, 'amount' => 500, 'date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();
        $transfer = BankTransfer::first();
        $this->reconcile($company, $owner, $bank, 'bank_transfer', $transfer->id);

        $this->actingAs($owner)->post(route('app.bank-transfers.void', $transfer))->assertSessionHasErrors('transfer');

        $this->assertSame('issued', $transfer->fresh()->status);
    }

    public function test_another_companys_reconciliation_never_blocks(): void
    {
        [$company, $owner, $bank, $expense] = $this->setUpAll();
        [$otherCompany, $otherOwner, $otherBank] = $this->setUpAll();   // both built before anyone signs in
        $this->pay($owner, $bank, $expense, 115)->assertSessionDoesntHaveErrors();
        $voucher = PaymentVoucher::first();
        $this->reconcile($otherCompany, $otherOwner, $otherBank, 'payment_voucher', $voucher->id);

        $this->actingAs($owner)->post(route('app.payment-vouchers.void', $voucher))->assertSessionDoesntHaveErrors();

        $this->assertSame('void', $voucher->fresh()->status);
    }
}
