<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Reports\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "check... if we missing something... please add it" — a custom
 * account had no way to be filed under a category at all; it always
 * fell into the generic "Other :type" catch-all on Trial Balance and
 * Balance Sheet, no matter how the company tried to organize its own
 * chart. A plain, free-text category field (with existing values
 * offered via a datalist) now lets a custom account join any existing
 * category — or start a new one — same as a seeded system account
 * already can via Account::categoryForCode().
 */
class AccountCategoryAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndOwner(): array
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_a_custom_account_can_be_created_with_an_existing_category(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();

        $this->actingAs($owner)->post(route('app.accounts.store'), [
            'code' => '1105', 'name' => 'Petty Cash Box', 'type' => 'asset', 'normal_balance' => 'debit',
            'category' => 'Cash and cash equivalents',
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $account = Account::where('company_id', $company->id)->where('code', '1105')->first();
        $this->assertSame('Cash and cash equivalents', $account->category);
    }

    public function test_a_custom_account_can_be_created_with_a_brand_new_category(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();

        $this->actingAs($owner)->post(route('app.accounts.store'), [
            'code' => '1600', 'name' => 'Prepaid Insurance', 'type' => 'asset', 'normal_balance' => 'debit',
            'category' => 'Prepaid Expenses',
        ])->assertRedirect();

        $account = Account::where('company_id', $company->id)->where('code', '1600')->first();
        $this->assertSame('Prepaid Expenses', $account->category);
    }

    public function test_leaving_the_category_blank_still_works_and_falls_back_to_other(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();

        $this->actingAs($owner)->post(route('app.accounts.store'), [
            'code' => '1999', 'name' => 'Uncategorized Thing', 'type' => 'asset', 'normal_balance' => 'debit',
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $account = Account::where('company_id', $company->id)->where('code', '1999')->first();
        $this->assertNull($account->category);
    }

    public function test_a_custom_accounts_category_can_be_edited(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $account = Account::create(['company_id' => $company->id, 'code' => '1998', 'name' => 'Custom Account', 'type' => 'asset', 'normal_balance' => 'debit', 'category' => 'Old Category']);

        $this->actingAs($owner)->put(route('app.accounts.update', $account), [
            'code' => '1998', 'name' => 'Custom Account', 'type' => 'asset', 'normal_balance' => 'debit',
            'category' => 'Current Assets',
        ])->assertRedirect();

        $this->assertSame('Current Assets', $account->fresh()->category);
    }

    public function test_a_system_accounts_category_cannot_be_changed_through_the_edit_form(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->first();
        $this->assertSame('Cash and cash equivalents', $bank->category);

        $this->actingAs($owner)->put(route('app.accounts.update', $bank), [
            'code' => $bank->code, 'name' => $bank->name, 'name_ar' => $bank->name_ar, 'type' => $bank->type,
            'normal_balance' => $bank->normal_balance, 'category' => 'Something Else', 'parent_account_id' => null,
        ])->assertRedirect();

        $this->assertSame('Cash and cash equivalents', $bank->fresh()->category);
    }

    public function test_a_custom_account_in_its_own_category_shows_up_on_the_trial_balance(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $account = Account::create(['company_id' => $company->id, 'code' => '1997', 'name' => 'Marketable Securities', 'type' => 'asset', 'normal_balance' => 'debit', 'category' => 'Investments']);
        $capital = Account::where('company_id', $company->id)->where('code', '3000')->first();
        app(LedgerPostingService::class)->post($company, 'manual', 1, 'Buy securities', now(), [
            ['account_id' => $account->id, 'debit' => 5000],
            ['account_id' => $capital->id, 'credit' => 5000],
        ]);

        $data = app(FinancialReportService::class)->trialBalanceGrouped($company, now()->startOfMonth(), now()->endOfMonth());

        $this->assertArrayHasKey('Investments', $data['types']['asset']['categories']->toArray());
    }

    /**
     * "Update the account types to include: Current Asset, Fixed Asset,
     * Contra-Asset, Current Liability, Long-Term Liability, COGS,
     * Operating Expense, and Other Income" — these are categories (the
     * broader asset/liability/equity/revenue/expense `type` column is
     * unaffected and stays a closed list). Suggested in the Chart of
     * Accounts form's category datalist alongside whatever categories
     * the company's own chart already uses, so a custom contra-asset
     * account is discoverable rather than something that only works if
     * you already know to flip normal_balance by hand.
     */
    public function test_the_standard_categories_are_suggested_even_for_a_brand_new_company(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();

        $response = $this->actingAs($owner)->get(route('app.accounts.index'));

        $response->assertOk();
        foreach (['Current Assets', 'Fixed Assets', 'Contra-Asset', 'Current Liabilities', 'Non-current Liabilities', 'Cost of Goods Sold', 'Operating Expenses', 'Other Income'] as $category) {
            $response->assertSee($category);
        }
    }

    public function test_a_custom_contra_asset_account_can_be_created_and_correctly_reduces_its_category_total(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();

        $response = $this->actingAs($owner)->post(route('app.accounts.store'), [
            'code' => '1410', 'name' => 'Allowance for Doubtful Accounts', 'type' => 'asset',
            'normal_balance' => 'credit', 'category' => 'Contra-Asset',
        ]);
        $response->assertSessionDoesntHaveErrors();

        $allowance = Account::where('company_id', $company->id)->where('code', '1410')->firstOrFail();
        $this->assertSame('Contra-Asset', $allowance->category);
        $this->assertSame('asset', $allowance->type);
        $this->assertSame('credit', $allowance->normal_balance);

        $ar = Account::where('company_id', $company->id)->where('code', '1200')->firstOrFail();
        $badDebtExpense = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();
        $capital = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        app(LedgerPostingService::class)->postManual($company, 'Invoice on account', now(), [
            ['account_id' => $ar->id, 'debit' => 2000],
            ['account_id' => $capital->id, 'credit' => 2000],
        ]);
        app(LedgerPostingService::class)->postManual($company, 'Bad debt estimate', now(), [
            ['account_id' => $badDebtExpense->id, 'debit' => 500],
            ['account_id' => $allowance->id, 'credit' => 500],
        ]);

        $bs = app(FinancialReportService::class)->balanceSheet($company, now());
        $arRow = $bs['assets']->first(fn ($r) => $r['account']->code === '1200');
        $allowanceRow = $bs['assets']->first(fn ($r) => $r['account']->code === '1410');
        $this->assertEqualsWithDelta(2000.0, $arRow['contribution'], 0.01);
        $this->assertEqualsWithDelta(-500.0, $allowanceRow['contribution'], 0.01, 'A contra-asset must subtract from total assets, not add to it.');
        $this->assertEqualsWithDelta(1500.0, $bs['totalAssets'], 0.01);
    }
}
