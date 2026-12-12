<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountMappingBranchOverride;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AccountController::destroy()/deactivate() already give a specific,
 * actionable error when an account is used in the company-wide
 * AccountMapping — but neither checked AccountMappingBranchOverride, the
 * per-branch equivalent. account_mapping_branch_overrides.account_id is
 * restrictOnDelete() at the DB level, so destroy() was never actually
 * destructive here — it just failed with the generic "still linked to
 * other records" exception-handler message instead of this method's own
 * friendly one, the only "in use" case this method didn't already cover.
 * deactivate() has no FK to catch it at all, so an account referenced
 * only by a branch override could be silently deactivated with no
 * warning that a branch's own mapping now quietly falls back to the
 * company default (AccountMapping::resolve()'s own is_active check).
 */
class AccountBranchOverrideDeletionGuardTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Branch Guard Co.', 'slug' => 'branch-guard-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeBranchOverrideAccount(User $owner): Account
    {
        $branch = Branch::create(['company_id' => $owner->company_id, 'name' => 'Jeddah Branch']);
        $jeddahRevenue = Account::create([
            'company_id' => $owner->company_id, 'code' => '4001', 'name' => 'Jeddah Revenue',
            'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true,
        ]);
        AccountMappingBranchOverride::create([
            'company_id' => $owner->company_id, 'branch_id' => $branch->id,
            'key' => 'DEFAULT_SALES_REVENUE', 'account_id' => $jeddahRevenue->id,
        ]);

        return $jeddahRevenue;
    }

    public function test_an_account_used_as_a_branch_override_cannot_be_deleted(): void
    {
        $owner = $this->makeOwner();
        $account = $this->makeBranchOverrideAccount($owner);

        $response = $this->actingAs($owner)->delete(route('app.accounts.destroy', $account));

        $response->assertSessionHasErrors('account');
        $this->assertDatabaseHas('accounts', ['id' => $account->id]);
    }

    public function test_an_account_used_as_a_branch_override_cannot_be_deactivated(): void
    {
        $owner = $this->makeOwner();
        $account = $this->makeBranchOverrideAccount($owner);

        $response = $this->actingAs($owner)->post(route('app.accounts.deactivate', $account));

        $response->assertSessionHasErrors('account');
        $this->assertTrue($account->fresh()->is_active);
    }

    public function test_an_account_with_no_branch_override_is_still_freely_deletable(): void
    {
        $owner = $this->makeOwner();
        $account = Account::create([
            'company_id' => $owner->company_id, 'code' => '9999', 'name' => 'Unused Account',
            'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->delete(route('app.accounts.destroy', $account));

        $response->assertSessionDoesntHaveErrors();
        $this->assertDatabaseMissing('accounts', ['id' => $account->id]);
    }
}
