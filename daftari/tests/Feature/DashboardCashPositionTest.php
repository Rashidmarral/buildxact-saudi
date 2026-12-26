<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardCashPositionTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'Cash Co.', 'slug' => 'cc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Role::seedSystemRoles($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function bank(Company $company, string $name, float $opening, array $extra = []): BankAccount
    {
        return BankAccount::create($extra + ['company_id' => $company->id, 'name' => $name, 'type' => 'bank', 'opening_balance' => $opening, 'currency' => 'SAR', 'is_active' => true]);
    }

    public function test_the_card_lists_each_account_and_the_total(): void
    {
        [$company, $owner] = $this->setUpAll();
        $this->bank($company, 'Al Rajhi Main', 12500);
        $this->bank($company, 'Till Cash', 300, ['type' => 'cash']);

        $this->actingAs($owner)->get(route('app.dashboard'))->assertOk()
            ->assertSee('Cash &amp; bank balances', false)
            ->assertSee('Al Rajhi Main')
            ->assertSee('Till Cash')
            ->assertSee(\App\Support\Money::format(12800));
    }

    public function test_it_follows_the_ledger_not_just_the_opening_balance(): void
    {
        [$company, $owner] = $this->setUpAll();
        $a = $this->bank($company, 'Main', 1000);
        $b = $this->bank($company, 'Cash', 0, ['type' => 'cash']);
        $this->actingAs($owner)->post(route('app.bank-transfers.store'), [
            'from_bank_account_id' => $a->id, 'to_bank_account_id' => $b->id, 'amount' => 400, 'fee_amount' => 10, 'date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();

        $this->get(route('app.dashboard'))->assertOk()
            ->assertSee(\App\Support\Money::format(590))
            ->assertSee(\App\Support\Money::format(400))
            ->assertSee(\App\Support\Money::format(990));
    }

    public function test_personal_custody_accounts_and_empty_inactive_ones_are_left_out(): void
    {
        [$company, $owner] = $this->setUpAll();
        $this->bank($company, 'Visible Bank', 100);
        $this->bank($company, 'Custody Wallet', 900, ['is_personal' => true]);
        $this->bank($company, 'Closed Old Account', 0, ['is_active' => false]);

        $this->actingAs($owner)->get(route('app.dashboard'))->assertOk()
            ->assertSee('Visible Bank')
            ->assertDontSee('Custody Wallet')
            ->assertDontSee('Closed Old Account');
    }

    public function test_a_foreign_currency_account_is_not_added_into_the_total(): void
    {
        [$company, $owner] = $this->setUpAll();
        $this->bank($company, 'SAR Main', 1000);
        $this->bank($company, 'USD Account', 5000, ['currency' => 'USD']);

        $response = $this->actingAs($owner)->get(route('app.dashboard'))->assertOk();
        $response->assertSee('USD Account');
        $response->assertSee('(SAR)', false);
        $this->assertStringNotContainsString(\App\Support\Money::format(6000), $response->getContent());
    }

    public function test_no_card_without_bank_accounts_and_it_can_be_hidden(): void
    {
        [$company, $owner] = $this->setUpAll();
        $this->actingAs($owner)->get(route('app.dashboard'))->assertOk()->assertDontSee('What is in your bank and cash accounts');

        $this->bank($company, 'Main', 50);
        $this->post(route('app.dashboard.preferences'), ['visible' => ['stats']])->assertRedirect();
        $html = $this->get(route('app.dashboard'))->getContent();
        $this->assertMatchesRegularExpression('/class="\s*hidden\s+mt-6[^"]*"[^>]*>\s*<div class="flex flex-wrap items-end justify-between gap-3">\s*<div>\s*<h2[^>]*>Cash &amp; bank balances/s', $html);
    }

    public function test_a_user_without_the_cash_and_banks_permission_does_not_see_balances(): void
    {
        [$company, $owner] = $this->setUpAll();
        $this->bank($company, 'Secret Account', 777);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Sales only', 'slug' => 'sales-only-'.uniqid(), 'permissions' => ['dashboard', 'invoices']]);
        $staff = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $staff->roles()->attach($role->id);

        $this->actingAs($staff)->get(route('app.dashboard'))->assertOk()->assertDontSee('Secret Account');
    }
}
