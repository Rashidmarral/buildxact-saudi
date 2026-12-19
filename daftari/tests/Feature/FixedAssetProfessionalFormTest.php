<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Attachment;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * "can you please make more professional fixed asset screen we need to
 * manually add categories it should slect categorey from the list user
 * have ability to create more categories ... add more if we are missing
 * in asset form anything that is require" — the category field moved
 * from free text to a managed list (FixedAssetCategoryControllerTest),
 * and the form/register itself gained Serial number, Location/Branch,
 * and Attachments — the fields a professional asset register is
 * generally expected to track.
 */
class FixedAssetProfessionalFormTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_the_create_form_offers_a_category_dropdown_and_a_manage_categories_link(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.create'));

        $response->assertOk();
        $response->assertSee('name="fixed_asset_category_id"', false);
        $response->assertDontSee('name="category"', false);
        $response->assertSee(__('Manage categories'));
        $response->assertSee(route('app.fixed-asset-categories.index'), false);
        // The default list was seeded as a side effect of visiting create().
        $response->assertSee('Vehicles');
    }

    public function test_registering_an_asset_saves_its_category_serial_number_and_branch(): void
    {
        $owner = $this->makeOwner();
        $category = FixedAssetCategory::create(['company_id' => $owner->company_id, 'name' => 'Vehicles']);
        $branch = Branch::create(['company_id' => $owner->company_id, 'name' => 'Riyadh Site', 'code' => 'RYD']);

        $response = $this->actingAs($owner)->post(route('app.fixed-assets.store'), [
            'name' => 'Toyota Hilux', 'fixed_asset_category_id' => $category->id, 'serial_number' => 'VIN123456',
            'branch_id' => $branch->id, 'acquisition_date' => now()->toDateString(), 'acquisition_cost' => 80000, 'useful_life_years' => 5,
        ]);

        $response->assertSessionDoesntHaveErrors();
        $asset = FixedAsset::where('company_id', $owner->company_id)->firstOrFail();
        $this->assertSame($category->id, $asset->fixed_asset_category_id);
        $this->assertSame('VIN123456', $asset->serial_number);
        $this->assertSame($branch->id, $asset->branch_id);
        $this->assertSame('Vehicles', $asset->categoryLabel());
    }

    public function test_a_pre_existing_asset_with_only_the_old_free_text_category_still_shows_it(): void
    {
        $owner = $this->makeOwner();
        $asset = FixedAsset::create(['company_id' => $owner->company_id, 'name' => 'Old Compressor', 'category' => 'Equipment', 'acquisition_date' => now(), 'acquisition_cost' => 1000, 'useful_life_years' => 5]);

        $this->assertSame('Equipment', $asset->categoryLabel());

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.show', $asset));
        $response->assertOk()->assertSee('Equipment');
    }

    public function test_a_category_a_now_inactive_asset_already_uses_still_appears_on_its_own_edit_form(): void
    {
        $owner = $this->makeOwner();
        $category = FixedAssetCategory::create(['company_id' => $owner->company_id, 'name' => 'Discontinued Line', 'is_active' => false]);
        $asset = FixedAsset::create(['company_id' => $owner->company_id, 'fixed_asset_category_id' => $category->id, 'name' => 'Old Scanner', 'acquisition_date' => now(), 'acquisition_cost' => 1000, 'useful_life_years' => 5]);

        $response = $this->actingAs($owner)->get(route('app.fixed-assets.edit', $asset));

        $response->assertOk();
        $response->assertSee('Discontinued Line');
    }

    public function test_an_attachment_can_be_added_to_and_removed_from_an_asset(): void
    {
        Storage::fake('public');
        $owner = $this->makeOwner();
        $asset = FixedAsset::create(['company_id' => $owner->company_id, 'name' => 'Laptop', 'acquisition_date' => now(), 'acquisition_cost' => 3216.52, 'useful_life_years' => 5]);

        $uploadResponse = $this->actingAs($owner)->post(route('app.fixed-assets.attachments.store', $asset), [
            'file' => UploadedFile::fake()->create('receipt.pdf', 200, 'application/pdf'),
        ]);

        $uploadResponse->assertSessionDoesntHaveErrors();
        $attachment = Attachment::where('attachable_type', FixedAsset::class)->where('attachable_id', $asset->id)->firstOrFail();
        $this->assertSame('receipt.pdf', $attachment->original_name);
        Storage::disk('public')->assertExists($attachment->path);

        $this->actingAs($owner)->get(route('app.fixed-assets.show', $asset))->assertOk()->assertSee('receipt.pdf');

        $destroyResponse = $this->actingAs($owner)->delete(route('app.fixed-assets.attachments.destroy', [$asset, $attachment]));

        $destroyResponse->assertSessionDoesntHaveErrors();
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
        Storage::disk('public')->assertMissing($attachment->path);
    }

    public function test_an_attachment_belonging_to_a_different_asset_cannot_be_removed_through_this_one(): void
    {
        Storage::fake('public');
        $owner = $this->makeOwner();
        $assetA = FixedAsset::create(['company_id' => $owner->company_id, 'name' => 'Laptop A', 'acquisition_date' => now(), 'acquisition_cost' => 1000, 'useful_life_years' => 5]);
        $assetB = FixedAsset::create(['company_id' => $owner->company_id, 'name' => 'Laptop B', 'acquisition_date' => now(), 'acquisition_cost' => 1000, 'useful_life_years' => 5]);

        $this->actingAs($owner)->post(route('app.fixed-assets.attachments.store', $assetA), [
            'file' => UploadedFile::fake()->create('receipt.pdf', 200, 'application/pdf'),
        ])->assertSessionDoesntHaveErrors();
        $attachment = Attachment::where('attachable_id', $assetA->id)->firstOrFail();

        $response = $this->actingAs($owner)->delete(route('app.fixed-assets.attachments.destroy', [$assetB, $attachment]));

        $response->assertNotFound();
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
    }
}
