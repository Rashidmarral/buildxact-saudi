<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Audit\CompanyAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FinancialReportService::bankReconciliationSummary() already computes a
 * 'difference' between a reconciliation's real bank statement balance
 * and this account's own book (GL) balance as of the same date — but
 * nothing surfaced that on the Company Audit page or the daily anomaly
 * check, so a real difference (a bank fee never recorded, a voucher
 * posted to the wrong account, a duplicate entry) could sit unnoticed
 * until someone happened to open the separate Bank Reconciliation
 * Summary report. Adds that comparison as a new Company Audit section.
 */
class CompanyAuditBankReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Bank Audit Co.', 'slug' => 'bank-audit-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function makeBankAccount(Company $company): BankAccount
    {
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bankAccount->glAccount();

        return $bankAccount->fresh();
    }

    public function test_the_section_is_ok_when_no_reconciliations_exist_in_the_period(): void
    {
        $company = $this->makeCompany();

        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'bank_reconciliation');
        $this->assertSame('ok', $section['status']);
        $this->assertTrue($section['items']->isEmpty());
    }

    public function test_the_section_is_ok_when_the_reconciled_balance_matches_the_book_balance(): void
    {
        $company = $this->makeCompany();
        $bankAccount = $this->makeBankAccount($company);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'Deposit', now()->subDays(2), [
            ['account_id' => $bankAccount->account->id, 'debit' => 1000],
            ['account_id' => $cash->id, 'credit' => 1000],
        ]);

        BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => now()->toDateString(), 'statement_ending_balance' => 1000, 'status' => 'completed',
        ]);

        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'bank_reconciliation');
        $this->assertSame('ok', $section['status']);
        $this->assertTrue($section['items']->isEmpty());
    }

    public function test_the_section_warns_when_the_reconciled_balance_disagrees_with_the_book_balance(): void
    {
        $company = $this->makeCompany();
        $bankAccount = $this->makeBankAccount($company);

        BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => now()->toDateString(), 'statement_ending_balance' => 500, 'status' => 'completed',
        ]);

        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'bank_reconciliation');
        $this->assertSame('warning', $section['status']);
        $this->assertCount(1, $section['items']);
        $this->assertTrue($section['items']->contains(fn ($item) => str_contains($item['label'], '500.00') && str_contains($item['label'], '0.00')));
    }

    public function test_a_second_companys_reconciliation_never_appears_in_the_first_companys_result(): void
    {
        $companyA = $this->makeCompany();
        $companyB = $this->makeCompany();
        $bankAccountB = $this->makeBankAccount($companyB);

        BankReconciliation::create([
            'company_id' => $companyB->id, 'bank_account_id' => $bankAccountB->id,
            'statement_date' => now()->toDateString(), 'statement_ending_balance' => 500, 'status' => 'completed',
        ]);

        $result = app(CompanyAuditService::class)->run($companyA, now()->startOfYear(), now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'bank_reconciliation');
        $this->assertSame('ok', $section['status']);
        $this->assertTrue($section['items']->isEmpty());
    }

    public function test_the_section_renders_on_the_audit_page(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bankAccount = $this->makeBankAccount($company);

        BankReconciliation::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => now()->toDateString(), 'statement_ending_balance' => 500, 'status' => 'completed',
        ]);

        $response = $this->actingAs($owner)->get(route('app.audit.index', ['period' => 'custom', 'from' => now()->startOfYear()->toDateString(), 'to' => now()->endOfYear()->toDateString()]));

        $response->assertOk();
        $response->assertSee(__('Bank reconciliation differences'));
    }
}
