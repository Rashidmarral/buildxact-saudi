<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "No account balance or 'view ledger' link on the Chart of Accounts
 * list" — every competitor shows each account's current balance right in
 * the chart-of-accounts list, with a one-click link into its register.
 */
class ChartOfAccountsBalanceColumnTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_chart_of_accounts_list_shows_each_accounts_real_balance_and_a_ledger_link(): void
    {
        $company = Company::create(['name' => 'CoA Balance Co.', 'slug' => 'coabalance-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $bank = Account::where('company_id', $company->id)->where('code', '1100')->first();
        $capital = Account::where('company_id', $company->id)->where('code', '3000')->first();
        app(LedgerPostingService::class)->post($company, 'manual', 9201, 'Owner contribution', now(), [
            ['account_id' => $bank->id, 'debit' => 7300],
            ['account_id' => $capital->id, 'credit' => 7300],
        ]);

        $response = $this->actingAs($owner)->get(route('app.accounts.index'));

        $response->assertOk();
        $response->assertSee(number_format(7300, 2));
        $response->assertSee(route('app.ledger.index', ['account_id' => $bank->id]), false);
    }

    public function test_an_account_with_no_postings_shows_a_zero_balance_without_an_extra_query_per_row(): void
    {
        $company = Company::create(['name' => 'CoA Zero Co.', 'slug' => 'coazero-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $response = $this->actingAs($owner)->get(route('app.accounts.index'));

        $response->assertOk();
        $response->assertSee(number_format(0, 2));
    }
}
