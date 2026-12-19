<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "we need to manually add categories it should select categorey from
 * the list user have ability to create more categories add some
 * categories as well that are rarely used for asset" — a per-company
 * managed list for the Fixed Asset form's category picker (mirrors
 * Expense Categories), seeded with a starting set so a company isn't
 * typing every category from scratch on day one.
 */
class FixedAssetCategoryControllerTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_visiting_the_index_page_seeds_a_starting_set_of_categories(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->get(route('app.fixed-asset-categories.index'));

        $response->assertOk();
        $response->assertSee('Vehicles');
        $response->assertSee('Heavy Equipment & Machinery');
        // A rarely-used one, explicitly requested — not just the obvious ones.
        $response->assertSee('Camp & Accommodation Equipment');
        $this->assertGreaterThanOrEqual(10, FixedAssetCategory::where('company_id', $owner->company_id)->count());
    }

    public function test_seeding_again_never_duplicates_or_touches_a_renamed_default(): void
    {
        $owner = $this->makeOwner();
        FixedAssetCategory::seedDefaults($owner->company_id);
        $countAfterFirst = FixedAssetCategory::where('company_id', $owner->company_id)->count();

        FixedAssetCategory::where('company_id', $owner->company_id)->where('name', 'Vehicles')->update(['name' => 'Company Cars']);
        FixedAssetCategory::seedDefaults($owner->company_id);

        $this->assertSame($countAfterFirst + 1, FixedAssetCategory::where('company_id', $owner->company_id)->count(), 'Re-seeding should only ever add the one default it could no longer find by name (re-added "Vehicles"), never duplicate the rest.');
        $this->assertTrue(FixedAssetCategory::where('company_id', $owner->company_id)->where('name', 'Company Cars')->exists(), 'The renamed default must be left alone, not reverted.');
    }

    public function test_a_user_can_add_their_own_category(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->post(route('app.fixed-asset-categories.store'), ['name' => 'Drones']);

        $response->assertSessionDoesntHaveErrors();
        $this->assertTrue(FixedAssetCategory::where('company_id', $owner->company_id)->where('name', 'Drones')->exists());
    }

    public function test_a_duplicate_name_for_the_same_company_is_rejected(): void
    {
        $owner = $this->makeOwner();
        FixedAssetCategory::create(['company_id' => $owner->company_id, 'name' => 'Vehicles']);

        $response = $this->actingAs($owner)->post(route('app.fixed-asset-categories.store'), ['name' => 'Vehicles']);

        $response->assertSessionHasErrors('name');
    }

    public function test_the_same_name_is_fine_for_a_different_company(): void
    {
        $ownerA = $this->makeOwner();
        FixedAssetCategory::create(['company_id' => $ownerA->company_id, 'name' => 'Vehicles']);
        $ownerB = $this->makeOwner();

        $response = $this->actingAs($ownerB)->post(route('app.fixed-asset-categories.store'), ['name' => 'Vehicles']);

        $response->assertSessionDoesntHaveErrors();
    }

    public function test_a_category_with_assets_registered_against_it_cannot_be_deleted(): void
    {
        $owner = $this->makeOwner();
        $category = FixedAssetCategory::create(['company_id' => $owner->company_id, 'name' => 'Vehicles']);
        FixedAsset::create(['company_id' => $owner->company_id, 'fixed_asset_category_id' => $category->id, 'name' => 'Pickup Truck', 'acquisition_date' => now(), 'acquisition_cost' => 50000, 'useful_life_years' => 5]);

        $response = $this->actingAs($owner)->delete(route('app.fixed-asset-categories.destroy', $category));

        $response->assertSessionHasErrors('fixed_asset_category');
        $this->assertDatabaseHas('fixed_asset_categories', ['id' => $category->id]);
    }

    public function test_an_empty_category_can_be_deleted(): void
    {
        $owner = $this->makeOwner();
        $category = FixedAssetCategory::create(['company_id' => $owner->company_id, 'name' => 'Drones']);

        $response = $this->actingAs($owner)->delete(route('app.fixed-asset-categories.destroy', $category));

        $response->assertSessionDoesntHaveErrors();
        $this->assertDatabaseMissing('fixed_asset_categories', ['id' => $category->id]);
    }

    public function test_a_company_owner_cannot_edit_another_companys_category(): void
    {
        $ownerA = $this->makeOwner();
        $category = FixedAssetCategory::create(['company_id' => $ownerA->company_id, 'name' => 'Vehicles']);
        $ownerB = $this->makeOwner();

        $response = $this->actingAs($ownerB)->get(route('app.fixed-asset-categories.edit', $category));

        $response->assertNotFound();
    }
}
