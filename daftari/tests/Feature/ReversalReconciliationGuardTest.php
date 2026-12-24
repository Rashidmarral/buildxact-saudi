<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Exceptions\ReconciliationLockedException;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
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
class ReversalReconciliationGuardTest extends TestCase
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

    private function lineMatch(Company $company, BankAccount $bank, int $lineId, string $status): BankStatementLine
    {
        $rec = BankReconciliation::create(['company_id' => $company->id, 'bank_account_id' => $bank->id, 'statement_date' => now()->toDateString(), 'statement_ending_balance' => 0, 'status' => $status]);

        return BankStatementLine::create(['company_id' => $company->id, 'bank_reconciliation_id' => $rec->id, 'date' => now()->toDateString(), 'description' => 'Line', 'amount' => -1000, 'matched_type' => 'journal_entry_line', 'matched_id' => $lineId]);
    }

    /** An employee loan of 1000 paid from the bank; returns [loan, the entry's bank line]. */
    private function loan(Company $company, User $owner, BankAccount $bank): array
    {
        $employee = Employee::create(['company_id' => $company->id, 'employee_number' => 'E-1', 'full_name' => 'Sami', 'hire_date' => now()->toDateString(), 'status' => 'active', 'basic_salary' => 5000]);
        $this->actingAs($owner)->post(route('app.employee-loans.store'), ['employee_id' => $employee->id, 'bank_account_id' => $bank->id, 'principal' => 1000, 'instalment' => 100, 'issued_on' => now()->toDateString()])->assertSessionDoesntHaveErrors();
        $loan = EmployeeLoan::firstOrFail();
        $line = JournalEntryLine::where('account_id', $bank->fresh()->glAccount()->id)->whereHas('journalEntry', fn ($q) => $q->where('source_type', 'employee_loan'))->firstOrFail();

        return [$loan, $line];
    }

    public function test_a_loan_matched_in_a_completed_reconciliation_cannot_be_cancelled(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        [$loan, $line] = $this->loan($company, $owner, $bank);
        $this->lineMatch($company, $bank, $line->id, 'completed');

        $this->post(route('app.employee-loans.cancel', $loan))->assertSessionHasErrors('loan');

        $this->assertSame('active', $loan->fresh()->status);
        $this->assertSame(0, JournalEntry::where('source_type', 'employee_loan_reversal')->count());
    }

    public function test_a_match_in_a_reconciliation_still_in_progress_is_released_on_cancel(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        [$loan, $line] = $this->loan($company, $owner, $bank);
        $statementLine = $this->lineMatch($company, $bank, $line->id, 'in_progress');

        $this->post(route('app.employee-loans.cancel', $loan))->assertSessionDoesntHaveErrors();

        $this->assertSame('cancelled', $loan->fresh()->status);
        $this->assertNull($statementLine->fresh()->matched_type);
    }

    public function test_an_unmatched_loan_still_cancels_normally(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        [$loan] = $this->loan($company, $owner, $bank);

        $this->post(route('app.employee-loans.cancel', $loan))->assertSessionDoesntHaveErrors();

        $this->assertSame('cancelled', $loan->fresh()->status);
    }

    public function test_the_guard_is_in_the_ledger_so_any_caller_is_covered(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        [$loan, $line] = $this->loan($company, $owner, $bank);
        $this->lineMatch($company, $bank, $line->id, 'completed');
        $ledger = app(LedgerPostingService::class);

        try {
            $ledger->reverse($company, 'employee_loan', $loan->id, 'Reverse');
            $this->fail('reverse() should have refused.');
        } catch (ReconciliationLockedException $e) {
            $this->assertStringContainsString('already completed', $e->getMessage());
        }

        try {
            $ledger->deletePosting($company, 'employee_loan', $loan->id);
            $this->fail('deletePosting() should have refused.');
        } catch (ReconciliationLockedException) {
            $this->assertSame(1, JournalEntry::where('source_type', 'employee_loan')->count());   // nothing was deleted
        }
    }

    public function test_deleting_a_posting_releases_a_match_in_an_open_reconciliation(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        [$loan, $line] = $this->loan($company, $owner, $bank);
        $statementLine = $this->lineMatch($company, $bank, $line->id, 'in_progress');

        app(LedgerPostingService::class)->deletePosting($company, 'employee_loan', $loan->id);

        $this->assertNull($statementLine->fresh()->matched_type);
        $this->assertSame(0, JournalEntry::where('source_type', 'employee_loan')->count());
    }

    public function test_another_companys_reconciliation_never_blocks(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        [$loan, $line] = $this->loan($company, $owner, $bank);
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $otherBank = BankAccount::create(['company_id' => $other->id, 'name' => 'Theirs', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 0]);
        // Their completed reconciliation points at a line id that happens to be a different number.
        $this->lineMatch($other, $otherBank, $line->id + 1000, 'completed');

        $this->post(route('app.employee-loans.cancel', $loan))->assertSessionDoesntHaveErrors();

        $this->assertSame('cancelled', $loan->fresh()->status);
    }

    public function test_a_refusal_does_not_stop_the_auto_reversing_journal_run_and_the_entry_stays_due(): void
    {
        [$company, $owner, $bank] = $this->setUpAll();
        $ledger = app(LedgerPostingService::class);
        $entry = $ledger->postManual($company, 'Accrual', now()->subDays(2), [
            ['account_id' => $bank->fresh()->glAccount()->id, 'debit' => 500],
            ['account_id' => \App\Models\AccountMapping::resolve($company->id, 'OTHER_INCOME_DEFAULT')->id, 'credit' => 500],
        ], now()->subDay());
        $this->lineMatch($company, $bank, $entry->lines()->where('account_id', $bank->fresh()->glAccount()->id)->firstOrFail()->id, 'completed');

        $this->artisan('journals:post-auto-reversals')->assertSuccessful();

        $this->assertNull($entry->fresh()->auto_reversed_at);   // retried once the reconciliation is reopened
        $this->assertSame(0, JournalEntry::where('source_type', 'manual_reversal')->count());
    }
}
