<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Role;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Audit\CompanyAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Next-Gen" AI Anomaly Detection + the Audit Pack's own "Negative
 * Balances Alert" ask: flag any Cash/Bank (or other asset) account that
 * goes below zero, any revenue account carrying an abnormal debit
 * balance, and any expense that's far above a vendor's recent average.
 * Extends the existing Company Audit self-check (CompanyAuditService)
 * with two new sections rather than building a parallel system, since
 * that's exactly the same shape of check it already runs.
 */
class CompanyAuditAnomalyChecksTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Anomaly Co.', 'slug' => 'anomaly-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_an_overdrawn_bank_account_is_flagged(): void
    {
        $company = $this->makeCompany();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();
        $expenseAccount = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();

        // Bank starts at 0 — paying an expense straight out of it without
        // ever depositing anything drives it negative.
        app(LedgerPostingService::class)->postManual($company, 'Paid from empty bank', now(), [
            ['account_id' => $expenseAccount->id, 'debit' => 5000],
            ['account_id' => $bank->id, 'credit' => 5000],
        ]);

        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'negative_balances');
        $this->assertSame('critical', $section['status']);
        $this->assertTrue($section['items']->contains(fn ($item) => str_contains($item['label'], $bank->name)));
    }

    public function test_a_healthy_bank_balance_is_not_flagged(): void
    {
        $company = $this->makeCompany();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'Capital injection', now(), [
            ['account_id' => $bank->id, 'debit' => 5000],
            ['account_id' => $equity->id, 'credit' => 5000],
        ]);

        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'negative_balances');
        $this->assertSame('ok', $section['status']);
        $this->assertTrue($section['items']->isEmpty());
    }

    public function test_a_revenue_account_with_an_abnormal_debit_balance_is_flagged(): void
    {
        $company = $this->makeCompany();
        $sales = Account::where('company_id', $company->id)->where('code', '4000')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        // Debiting Sales Revenue directly (instead of crediting it, or
        // routing a real reversal through Sales Returns/Discounts, which
        // are deliberately debit-normal contra-revenue accounts) is never
        // correct — it's exactly the kind of posting mistake this exists
        // to catch.
        app(LedgerPostingService::class)->postManual($company, 'Miscoded reversal', now(), [
            ['account_id' => $sales->id, 'debit' => 1000],
            ['account_id' => $cash->id, 'credit' => 1000],
        ]);

        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'negative_balances');
        $this->assertSame('critical', $section['status']);
        $this->assertTrue($section['items']->contains(fn ($item) => str_contains($item['label'], $sales->name)));
    }

    public function test_a_genuine_contra_revenue_account_in_debit_is_not_flagged(): void
    {
        $company = $this->makeCompany();
        $discounts = Account::where('company_id', $company->id)->where('code', '4100')->firstOrFail();
        $sales = Account::where('company_id', $company->id)->where('code', '4000')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'Sale with a discount', now(), [
            ['account_id' => $cash->id, 'debit' => 900],
            ['account_id' => $discounts->id, 'debit' => 100],
            ['account_id' => $sales->id, 'credit' => 1000],
        ]);

        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'negative_balances');
        $this->assertSame('ok', $section['status']);
    }

    public function test_an_expense_far_above_its_vendors_recent_average_is_flagged(): void
    {
        $company = $this->makeCompany();
        $from = now()->startOfYear();
        $to = now()->endOfYear();

        // Baseline: three ordinary expenses from the same vendor in the
        // 3 months right before the period, averaging 1,000.
        foreach ([900, 1000, 1100] as $amount) {
            Expense::create([
                'company_id' => $company->id, 'vendor_name' => 'ACME Supplies', 'description' => 'Monthly supplies',
                'amount' => $amount, 'gross_amount' => $amount, 'vat_amount' => 0, 'tax_category' => 'standard_15',
                'expense_date' => $from->copy()->subMonths(2), 'status' => 'approved',
            ]);
        }

        // This period's expense is 5,000 — 5x the 1,000 average, comfortably past the 300%-higher (4x) threshold.
        $spike = Expense::create([
            'company_id' => $company->id, 'vendor_name' => 'ACME Supplies', 'description' => 'Unusual bulk order',
            'amount' => 5000, 'gross_amount' => 5000, 'vat_amount' => 0, 'tax_category' => 'standard_15',
            'expense_date' => $from->copy()->addDay(), 'status' => 'approved',
        ]);

        $result = app(CompanyAuditService::class)->run($company, $from, $to);

        $section = collect($result['sections'])->firstWhere('key', 'expense_spikes');
        $this->assertSame('warning', $section['status']);
        $this->assertTrue($section['items']->contains(fn ($item) => $item['url'] === route('app.expenses.edit', $spike)));
    }

    public function test_an_expense_only_moderately_above_average_is_not_flagged(): void
    {
        $company = $this->makeCompany();
        $from = now()->startOfYear();
        $to = now()->endOfYear();

        Expense::create([
            'company_id' => $company->id, 'vendor_name' => 'ACME Supplies', 'description' => 'Monthly supplies',
            'amount' => 1000, 'gross_amount' => 1000, 'vat_amount' => 0, 'tax_category' => 'standard_15',
            'expense_date' => $from->copy()->subMonths(2), 'status' => 'approved',
        ]);

        Expense::create([
            'company_id' => $company->id, 'vendor_name' => 'ACME Supplies', 'description' => 'A bit more this time',
            'amount' => 2000, 'gross_amount' => 2000, 'vat_amount' => 0, 'tax_category' => 'standard_15',
            'expense_date' => $from->copy()->addDay(), 'status' => 'approved',
        ]);

        $result = app(CompanyAuditService::class)->run($company, $from, $to);

        $section = collect($result['sections'])->firstWhere('key', 'expense_spikes');
        $this->assertSame('ok', $section['status']);
        $this->assertTrue($section['items']->isEmpty());
    }

    public function test_a_brand_new_vendors_first_expense_has_no_baseline_to_compare_against(): void
    {
        $company = $this->makeCompany();
        $from = now()->startOfYear();
        $to = now()->endOfYear();

        Expense::create([
            'company_id' => $company->id, 'vendor_name' => 'Brand New Vendor', 'description' => 'First ever order',
            'amount' => 50000, 'gross_amount' => 50000, 'vat_amount' => 0, 'tax_category' => 'standard_15',
            'expense_date' => $from->copy()->addDay(), 'status' => 'approved',
        ]);

        $result = app(CompanyAuditService::class)->run($company, $from, $to);

        $section = collect($result['sections'])->firstWhere('key', 'expense_spikes');
        $this->assertSame('ok', $section['status']);
    }

    public function test_the_anomaly_sections_render_on_the_audit_page(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();
        $expenseAccount = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'Paid from empty bank', now(), [
            ['account_id' => $expenseAccount->id, 'debit' => 5000],
            ['account_id' => $bank->id, 'credit' => 5000],
        ]);

        $response = $this->actingAs($owner)->get(route('app.audit.index'));

        $response->assertOk();
        $response->assertSee(__('Negative or abnormal account balances'));
        $response->assertSee($bank->name);
    }
}
