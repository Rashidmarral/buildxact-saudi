<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "there is other person Rashid who manage daily basis local expenses how
 * can i track payment for him" — a custodian's float is just a BankAccount
 * flagged is_personal/personal_owner_name (see BankAccountPersonalFlagTest);
 * this page collects every such account into one glance with its current
 * balance, instead of opening each one's statement individually.
 *
 * Transfers/expenses are posted through the real routes (not
 * BankTransfer::create()/Expense::create() directly) so they actually
 * reach the GL — see BankAccountBalanceReflectsAllGlActivityTest for why
 * BankAccount::currentBalance() now reads the ledger line itself rather
 * than hand-summing these tables.
 */
class CashCustodyDashboardTest extends TestCase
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

    private function makeBankAccount(Company $company, User $owner, array $overrides = []): BankAccount
    {
        $name = $overrides['name'] ?? 'Account';
        $this->actingAs($owner)->post(route('app.bank-accounts.store'), array_merge([
            'name' => $name, 'type' => 'cash', 'currency' => 'SAR',
        ], $overrides))->assertSessionDoesntHaveErrors();

        return BankAccount::where('company_id', $company->id)->where('name', $name)->firstOrFail();
    }

    public function test_the_dashboard_lists_only_custody_accounts_with_their_balances_and_a_total(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $main = $this->makeBankAccount($company, $owner, ['name' => 'SNB Main Account', 'type' => 'bank']);
        $khalid = $this->makeBankAccount($company, $owner, ['name' => 'Khalid - Site Custody', 'is_personal' => true, 'personal_owner_name' => 'Khalid']);
        $rashid = $this->makeBankAccount($company, $owner, ['name' => 'Rashid - Daily Expenses', 'is_personal' => true, 'personal_owner_name' => 'Rashid']);

        // The 10,000 advance to Khalid, then two real site costs out of it.
        $this->actingAs($owner)->post(route('app.bank-transfers.store'), [
            'from_bank_account_id' => $main->id, 'to_bank_account_id' => $khalid->id, 'amount' => 10000, 'date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();
        $this->actingAs($owner)->post(route('app.expenses.store'), [
            'bank_account_id' => $khalid->id, 'vendor_name' => 'Site Inspector', 'gross_amount' => 1000, 'tax_category' => 'zero_rated', 'expense_date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();
        $this->actingAs($owner)->post(route('app.expenses.store'), [
            'bank_account_id' => $khalid->id, 'vendor_name' => 'Site Inspector', 'gross_amount' => 1600, 'tax_category' => 'zero_rated', 'expense_date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();

        // A small float for Rashid.
        $this->actingAs($owner)->post(route('app.bank-transfers.store'), [
            'from_bank_account_id' => $main->id, 'to_bank_account_id' => $rashid->id, 'amount' => 2000, 'date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();

        $response = $this->actingAs($owner)->get(route('app.cash-custody.index'));

        $response->assertOk();
        $response->assertSee('Khalid');
        $response->assertSee('Rashid');
        $response->assertDontSee('SNB Main Account');
        // Khalid: 10,000 - 1,000 - 1,600 = 7,400 still unaccounted.
        $response->assertSee(Money::format(7400));
        $response->assertSee(Money::format(2000));
        // Total out with custodians: 7,400 + 2,000 = 9,400.
        $response->assertSee(Money::format(9400));
    }

    public function test_the_dashboard_shows_an_empty_state_with_no_custody_accounts(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Main Account', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $response = $this->actingAs($owner)->get(route('app.cash-custody.index'));

        $response->assertOk();
        $response->assertSee(__('No custody accounts yet. Add a cash or bank account and mark it "Personal / held by" with the person\'s name — e.g. "Khalid – Site Custody".'));
    }
}
