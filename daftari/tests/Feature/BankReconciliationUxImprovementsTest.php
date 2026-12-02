<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Income;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * "we can not directly import or add those transaction directly to our
 * system if that transaction is not registered ... improve the design of
 * reconciliation screen if we need to remove lines add select option to
 * remove multiple lines at a time ... what happened if i import the bank
 * statement again what happened to already imported statement lines".
 */
class BankReconciliationUxImprovementsTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwnerAndReconciliation(): array
    {
        $company = Company::create(['name' => 'UX Co.', 'slug' => 'uxco-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $reconciliation = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-06-30', 'statement_ending_balance' => 0, 'status' => 'in_progress',
        ]);

        return [$company, $owner, $bankAccount, $reconciliation];
    }

    public function test_reimporting_the_same_statement_skips_already_imported_lines_as_duplicates(): void
    {
        [, $owner, , $reconciliation] = $this->makeOwnerAndReconciliation();

        $csv = "date,description,amount\n2026-06-11,Deposit from Client A,1000\n2026-06-12,Unrelated fee,-50\n";

        $first = $this->actingAs($owner)->post(route('app.bank-reconciliations.import', $reconciliation), [
            'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
        ]);
        $first->assertSessionHas('status', '2 of 2 statement lines imported.');
        $this->assertSame(2, BankStatementLine::count());

        $second = $this->actingAs($owner)->post(route('app.bank-reconciliations.import', $reconciliation), [
            'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
        ]);
        $second->assertSessionHas('status', '0 of 2 statement lines imported.');
        $this->assertSame(2, BankStatementLine::count(), 'Re-importing the identical file must not create duplicate lines.');

        $errors = $second->baseResponse->getSession()->get('import_errors');
        $this->assertStringContainsString('duplicate', strtolower($errors[0]));
    }

    public function test_a_genuinely_repeated_transaction_on_a_different_statement_still_imports(): void
    {
        [$company, $owner, $bankAccount] = $this->makeOwnerAndReconciliation();
        $csv = "date,description,amount\n2026-06-11,Deposit from Client A,1000\n";

        $first = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-06-30', 'statement_ending_balance' => 1000, 'status' => 'in_progress',
        ]);
        $this->actingAs($owner)->post(route('app.bank-reconciliations.import', $first), ['file' => UploadedFile::fake()->createWithContent('a.csv', $csv)]);

        $second = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-07-31', 'statement_ending_balance' => 2000, 'status' => 'in_progress',
        ]);
        $response = $this->actingAs($owner)->post(route('app.bank-reconciliations.import', $second), ['file' => UploadedFile::fake()->createWithContent('b.csv', $csv)]);

        $response->assertSessionHas('status', '1 of 1 statement lines imported.');
        $this->assertSame(2, BankStatementLine::count());
    }

    public function test_multiple_statement_lines_can_be_removed_in_one_bulk_action(): void
    {
        [$company, $owner, , $reconciliation] = $this->makeOwnerAndReconciliation();
        $a = $reconciliation->lines()->create(['company_id' => $company->id, 'date' => '2026-06-01', 'description' => 'Bad row 1', 'amount' => -1]);
        $b = $reconciliation->lines()->create(['company_id' => $company->id, 'date' => '2026-06-02', 'description' => 'Bad row 2', 'amount' => -2]);
        $keep = $reconciliation->lines()->create(['company_id' => $company->id, 'date' => '2026-06-03', 'description' => 'Keep me', 'amount' => -3]);

        $response = $this->actingAs($owner)->delete(route('app.bank-reconciliations.destroy-lines', $reconciliation), [
            'line_ids' => [$a->id, $b->id],
        ]);

        $response->assertSessionDoesntHaveErrors();
        $this->assertNull(BankStatementLine::find($a->id));
        $this->assertNull(BankStatementLine::find($b->id));
        $this->assertNotNull(BankStatementLine::find($keep->id));
    }

    public function test_bulk_remove_cannot_reach_a_line_belonging_to_a_different_reconciliation(): void
    {
        [$company, $owner, $bankAccount, $reconciliation] = $this->makeOwnerAndReconciliation();
        $otherReconciliation = BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-07-31', 'statement_ending_balance' => 0, 'status' => 'in_progress',
        ]);
        $foreignLine = $otherReconciliation->lines()->create(['company_id' => $company->id, 'date' => '2026-07-01', 'description' => 'Not yours', 'amount' => -1]);

        $this->actingAs($owner)->delete(route('app.bank-reconciliations.destroy-lines', $reconciliation), ['line_ids' => [$foreignLine->id]]);

        $this->assertNotNull(BankStatementLine::find($foreignLine->id));
    }

    public function test_recording_a_new_expense_from_an_unmatched_outflow_line_auto_matches_it(): void
    {
        [$company, $owner, $bankAccount, $reconciliation] = $this->makeOwnerAndReconciliation();
        $line = $reconciliation->lines()->create(['company_id' => $company->id, 'date' => '2026-06-06', 'description' => 'Transfer Fees', 'amount' => -1]);

        $createForm = $this->actingAs($owner)->get(route('app.expenses.create', [
            'bank_account_id' => $bankAccount->id, 'reconciliation_id' => $reconciliation->id,
            'bank_statement_line_id' => $line->id, 'date' => '2026-06-06', 'amount' => -1, 'description' => 'Transfer Fees',
        ]));
        $createForm->assertOk();
        $createForm->assertSee('bank_statement_line_id', false);

        $response = $this->actingAs($owner)->post(route('app.expenses.store'), [
            'bank_account_id' => $bankAccount->id, 'bank_statement_line_id' => $line->id,
            'gross_amount' => 1, 'tax_category' => 'zero_rated', 'expense_date' => '2026-06-06',
            'vendor_name' => 'Bank', 'description' => 'Transfer Fees',
        ]);

        $response->assertRedirect(route('app.bank-reconciliations.show', $reconciliation));
        $line->refresh();
        $this->assertSame('expense', $line->matched_type);
        $expense = Expense::findOrFail($line->matched_id);
        $this->assertSame(1.0, (float) $expense->gross_amount);
    }

    public function test_recording_a_new_income_from_an_unmatched_inflow_line_auto_matches_it(): void
    {
        [$company, $owner, $bankAccount, $reconciliation] = $this->makeOwnerAndReconciliation();
        $line = $reconciliation->lines()->create(['company_id' => $company->id, 'date' => '2026-05-19', 'description' => 'Payment Systems', 'amount' => 500]);

        $response = $this->actingAs($owner)->post(route('app.incomes.store'), [
            'bank_account_id' => $bankAccount->id, 'bank_statement_line_id' => $line->id,
            'gross_amount' => 500, 'tax_category' => 'exempt', 'income_date' => '2026-05-19',
            'payer_name' => 'Payment Systems', 'description' => 'Payment Systems',
        ]);

        $response->assertRedirect(route('app.bank-reconciliations.show', $reconciliation));
        $line->refresh();
        $this->assertSame('income', $line->matched_type);
        $income = Income::findOrFail($line->matched_id);
        $this->assertSame(500.0, (float) $income->gross_amount);
    }

    public function test_recording_a_new_transaction_never_matches_a_line_that_is_already_matched(): void
    {
        [$company, $owner, $bankAccount, $reconciliation] = $this->makeOwnerAndReconciliation();
        $existingIncome = Income::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'payer_name' => 'Someone else', 'amount' => 500, 'gross_amount' => 500, 'vat_amount' => 0,
            'tax_category' => 'exempt', 'income_date' => '2026-05-19', 'status' => 'received',
        ]);
        $line = $reconciliation->lines()->create([
            'company_id' => $company->id, 'date' => '2026-05-19', 'description' => 'Payment Systems', 'amount' => 500,
            'matched_type' => 'income', 'matched_id' => $existingIncome->id,
        ]);

        $this->actingAs($owner)->post(route('app.incomes.store'), [
            'bank_account_id' => $bankAccount->id, 'bank_statement_line_id' => $line->id,
            'gross_amount' => 500, 'tax_category' => 'exempt', 'income_date' => '2026-05-19',
            'payer_name' => 'Payment Systems', 'description' => 'Payment Systems',
        ]);

        $this->assertSame($existingIncome->id, $line->fresh()->matched_id, 'An already-matched line must never be re-matched to a newly created record.');
    }
}
