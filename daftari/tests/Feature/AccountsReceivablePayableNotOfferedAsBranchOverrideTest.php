<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The branch account-overrides settings page promises "Sales and
 * purchases posted under this branch use these accounts instead of the
 * company default, for any key set below" — but ACCOUNTS_RECEIVABLE/
 * ACCOUNTS_PAYABLE used to be in that list even though
 * LedgerPostingService::receivableAccount()/payableAccount() always
 * route to the client's/supplier's own dedicated sub-account
 * (Client::glAccount()/Supplier::glAccount()) first, which is built once
 * off the company-wide default and carries no branch concept at all.
 * Every real Invoice/Bill always has a client/supplier, so a branch
 * override for either key had zero observable effect on essentially any
 * real document — exactly what the settings page claimed it would
 * affect. Both keys are now excluded from branchOverridableKeys() so the
 * settings page stops offering a control that silently does nothing.
 */
class AccountsReceivablePayableNotOfferedAsBranchOverrideTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Branch AR AP Co.', 'slug' => 'branch-arap-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    public function test_accounts_receivable_and_payable_are_not_in_the_branch_overridable_key_list(): void
    {
        $this->assertNotContains('ACCOUNTS_RECEIVABLE', AccountMapping::branchOverridableKeys());
        $this->assertNotContains('ACCOUNTS_PAYABLE', AccountMapping::branchOverridableKeys());
    }

    public function test_ar_retention_and_other_working_keys_remain_branch_overridable(): void
    {
        $keys = AccountMapping::branchOverridableKeys();

        $this->assertContains('AR_RETENTION', $keys);
        $this->assertContains('DEFAULT_SALES_REVENUE', $keys);
        $this->assertContains('DEFAULT_OPERATING_EXPENSES', $keys);
        $this->assertContains('VAT_INPUT', $keys);
        $this->assertContains('VAT_OUTPUT', $keys);
    }

    public function test_the_branch_mappings_settings_page_no_longer_offers_accounts_receivable_or_payable(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Jeddah Branch']);

        $response = $this->actingAs($owner)->get(route('app.accounts.branch-mappings', $branch));

        $response->assertOk();
        $response->assertDontSee(__('Accounts payable (suppliers)'));
        $response->assertDontSee(__('Accounts receivable (customers)'));
    }

    public function test_setting_a_branch_override_for_accounts_payable_is_now_rejected(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Jeddah Branch']);
        $apAccount = AccountMapping::resolve($company->id, 'ACCOUNTS_PAYABLE');

        $response = $this->actingAs($owner)->post(route('app.accounts.branch-mappings.update', $branch), [
            'key' => 'ACCOUNTS_PAYABLE', 'account_id' => $apAccount->id,
        ]);

        $response->assertSessionHasErrors('key');
        $this->assertDatabaseMissing('account_mapping_branch_overrides', ['branch_id' => $branch->id, 'key' => 'ACCOUNTS_PAYABLE']);
    }
}
