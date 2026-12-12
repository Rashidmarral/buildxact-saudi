<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "why i can't select system accounts like on creating asset it shows
 * the account that i will create not from the system account" — the
 * "Fixed asset GL account" dropdown used to list every active account
 * in the company regardless of type (liabilities, revenue, expense,
 * equity all mixed in with the real asset accounts), so the system's
 * own seeded "1500 — Fixed Assets" account was buried in a long,
 * irrelevant list. Scoped to asset-type, non-contra accounts only.
 */
class FixedAssetGlAccountDropdownTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Asset Co.', 'slug' => 'asset-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_the_create_form_offers_the_system_fixed_assets_account(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.create'));

        $response->assertOk();
        $response->assertSee('1500 — Fixed Assets', false);
    }

    public function test_the_dropdown_excludes_non_asset_accounts(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.create'));

        $response->assertOk();
        // Code 2000 is Accounts Payable (liability), 4000 is Sales
        // Revenue — neither belongs in a "capitalize this asset to..."
        // picker.
        $response->assertDontSee('2000 — Accounts Payable', false);
        $response->assertDontSee('4000 — Sales Revenue', false);
    }

    public function test_the_dropdown_excludes_the_contra_accumulated_depreciation_account(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.create'));

        $response->assertOk();
        $response->assertDontSee('1550 — Accumulated Depreciation', false);
    }

    public function test_a_custom_asset_type_account_appears_alongside_the_system_ones(): void
    {
        $owner = $this->makeOwner();
        Account::create(['company_id' => $owner->company_id, 'code' => '1510', 'name' => 'Office Equipment', 'type' => 'asset', 'normal_balance' => 'debit']);

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.create'));

        $response->assertOk();
        $response->assertSee('1510 — Office Equipment', false);
    }

    public function test_the_edit_form_uses_the_same_scoped_dropdown(): void
    {
        $owner = $this->makeOwner();
        $fixedAssetsAccount = Account::where('company_id', $owner->company_id)->where('code', '1500')->firstOrFail();

        $asset = FixedAsset::create([
            'company_id' => $owner->company_id, 'account_id' => $fixedAssetsAccount->id, 'name' => 'Delivery Van',
            'acquisition_date' => now()->toDateString(), 'acquisition_cost' => 24000, 'salvage_value' => 0,
            'useful_life_years' => 5, 'depreciation_method' => 'straight_line', 'status' => 'active',
        ]);

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.edit', $asset));

        $response->assertOk();
        $response->assertSee('1500 — Fixed Assets', false);
        $response->assertDontSee('2000 — Accounts Payable', false);
    }
}
