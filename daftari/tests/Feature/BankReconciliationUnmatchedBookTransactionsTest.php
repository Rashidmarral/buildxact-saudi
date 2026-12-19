<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\Income;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "my account balance in bank and in pp exactly matches i have start the
 * reconciliation but it's not matched it i don't know why" — the overall
 * balance agreeing while individual statement lines wouldn't match meant
 * real bank movements existed in the books that unmatchedBookTransactions()
 * simply never looked for: a manual journal entry (a SADAD payment, a bank
 * fee, an internal transfer entered by hand), a general Income not tied to
 * an invoice, and a Payroll run's net salaries once actually paid out of
 * this account. Each is now offered as a reconciliation candidate.
 */
class BankReconciliationUnmatchedBookTransactionsTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwnerAndBank(): array
    {
        $company = Company::create(['name' => 'Second Co.', 'slug' => 'secondco-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        return [$company, $owner, $bankAccount];
    }

    public function test_a_manual_journal_entry_posted_to_this_account_is_offered_as_a_candidate(): void
    {
        [$company, $owner, $bankAccount] = $this->makeOwnerAndBank();
        $bankGl = $bankAccount->glAccount();
        $feesExpense = Account::where('company_id', $company->id)->where('code', '5000')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'SADAD Payment 020-3145260949263001', \Carbon\Carbon::parse('2026-10-06'), [
            ['account_id' => $feesExpense->id, 'debit' => 3113.41],
            ['account_id' => $bankGl->id, 'credit' => 3113.41],
        ]);

        $reconciliation = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-10-31', 'statement_ending_balance' => -3113.41, 'status' => 'in_progress',
        ]);

        $response = $this->actingAs($owner)->get(route('app.bank-reconciliations.show', $reconciliation));

        $response->assertOk();
        $response->assertSee('SADAD Payment', false);
    }

    public function test_a_bank_tied_income_is_offered_as_a_candidate(): void
    {
        [$company, $owner, $bankAccount] = $this->makeOwnerAndBank();
        $revenue = Account::where('company_id', $company->id)->where('code', '4000')->firstOrFail();

        Income::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id, 'account_id' => $revenue->id,
            'payer_name' => 'Payment Systems', 'amount' => 500, 'gross_amount' => 500, 'vat_amount' => 0,
            'tax_category' => 'exempt', 'income_date' => '2026-05-19', 'status' => 'received',
        ]);

        $reconciliation = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-05-31', 'statement_ending_balance' => 500, 'status' => 'in_progress',
        ]);

        $response = $this->actingAs($owner)->get(route('app.bank-reconciliations.show', $reconciliation));

        $response->assertOk();
        $response->assertSee('Payment Systems', false);
    }

    public function test_a_paid_payroll_run_is_offered_as_a_candidate(): void
    {
        [$company, $owner, $bankAccount] = $this->makeOwnerAndBank();

        $payrollRun = PayrollRun::create([
            'company_id' => $company->id, 'run_number' => 'PR-0001', 'period_month' => 10, 'period_year' => 2026,
            'pay_date' => '2026-10-25', 'bank_account_id' => $bankAccount->id, 'status' => 'paid', 'paid_at' => '2026-10-25',
            'total_gross' => 5000, 'total_gosi_employee' => 450, 'total_gosi_employer' => 600,
            'total_other_deductions' => 0, 'total_net' => 4550,
        ]);

        $reconciliation = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-10-31', 'statement_ending_balance' => -4550, 'status' => 'in_progress',
        ]);

        $response = $this->actingAs($owner)->get(route('app.bank-reconciliations.show', $reconciliation));

        $response->assertOk();
        $response->assertSee($payrollRun->run_number, false);
    }

    public function test_a_journal_entry_line_already_matched_in_one_reconciliation_is_not_offered_again(): void
    {
        [$company, $owner, $bankAccount] = $this->makeOwnerAndBank();
        $bankGl = $bankAccount->glAccount();
        $feesExpense = Account::where('company_id', $company->id)->where('code', '5000')->firstOrFail();

        $entry = app(LedgerPostingService::class)->postManual($company, 'Transfer Fees', \Carbon\Carbon::parse('2026-10-06'), [
            ['account_id' => $feesExpense->id, 'debit' => 1],
            ['account_id' => $bankGl->id, 'credit' => 1],
        ]);
        $line = $entry->lines()->where('account_id', $bankGl->id)->firstOrFail();

        $first = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-10-31', 'statement_ending_balance' => -1, 'status' => 'in_progress',
        ]);
        $first->lines()->create([
            'company_id' => $company->id, 'date' => '2026-10-06', 'description' => 'Fee', 'amount' => -1,
            'matched_type' => 'journal_entry_line', 'matched_id' => $line->id,
        ]);

        $second = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-11-30', 'statement_ending_balance' => -1, 'status' => 'in_progress',
        ]);

        $response = $this->actingAs($owner)->get(route('app.bank-reconciliations.show', $second));

        $response->assertOk();
        $response->assertDontSee('Transfer Fees', false);
    }
}
