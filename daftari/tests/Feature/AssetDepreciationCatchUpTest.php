<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\AssetDepreciationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "i have added more asset before and never run depreciation like those
 * asset registered in previous month ... how i will run past added
 * asset" — "Run depreciation" (and the monthly scheduled command) used
 * to only ever post the CURRENT month, so an asset registered months
 * ago with nobody clicking it in between stayed at zero accumulated
 * depreciation forever; the next click would only add the current
 * month on top of that gap, never close it. postCatchUpForCompany()
 * walks every month since the earliest active asset's acquisition
 * through now and posts each one in turn.
 */
class AssetDepreciationCatchUpTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Catch-up Co.', 'slug' => 'catchup-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    public function test_catching_up_posts_every_missed_month_since_acquisition(): void
    {
        $company = $this->makeCompany();
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Laptop', 'acquisition_date' => now()->subMonthsNoOverflow(3)->startOfMonth(),
            'acquisition_cost' => 6000, 'useful_life_years' => 5,
        ]);

        $posted = app(AssetDepreciationService::class)->postCatchUpForCompany($company);

        // This month plus the 3 before it — 4 months total.
        $this->assertSame(4, $posted);
        $this->assertEqualsWithDelta($asset->monthlyDepreciation() * 4, (float) $asset->fresh()->accumulated_depreciation, 0.01);
        $this->assertSame(4, JournalEntry::where('company_id', $company->id)->where('source_type', 'fixed_asset_depreciation')->count());
    }

    public function test_running_it_twice_never_double_posts(): void
    {
        $company = $this->makeCompany();
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Laptop', 'acquisition_date' => now()->subMonthsNoOverflow(2)->startOfMonth(),
            'acquisition_cost' => 3000, 'useful_life_years' => 5,
        ]);
        $service = app(AssetDepreciationService::class);

        $firstRun = $service->postCatchUpForCompany($company);
        $secondRun = $service->postCatchUpForCompany($company);

        $this->assertSame(3, $firstRun);
        $this->assertSame(0, $secondRun);
        $this->assertEqualsWithDelta($asset->monthlyDepreciation() * 3, (float) $asset->fresh()->accumulated_depreciation, 0.01);
    }

    public function test_an_asset_acquired_later_is_never_charged_for_a_month_before_it_existed(): void
    {
        $company = $this->makeCompany();
        $oldAsset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Old Printer', 'acquisition_date' => now()->subMonthsNoOverflow(5)->startOfMonth(),
            'acquisition_cost' => 1000, 'useful_life_years' => 5,
        ]);
        $newAsset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'New Laptop', 'acquisition_date' => now()->subMonthsNoOverflow(1)->startOfMonth(),
            'acquisition_cost' => 1200, 'useful_life_years' => 5,
        ]);

        app(AssetDepreciationService::class)->postCatchUpForCompany($company);

        // 6 months (5 back + this one) for the old asset, only 2 for the new one.
        $this->assertEqualsWithDelta($oldAsset->monthlyDepreciation() * 6, (float) $oldAsset->fresh()->accumulated_depreciation, 0.01);
        $this->assertEqualsWithDelta($newAsset->monthlyDepreciation() * 2, (float) $newAsset->fresh()->accumulated_depreciation, 0.01);
    }

    public function test_a_locked_month_is_skipped_but_catch_up_still_reaches_every_open_month_after_it(): void
    {
        $company = $this->makeCompany();
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Laptop', 'acquisition_date' => now()->subMonthsNoOverflow(3)->startOfMonth(),
            'acquisition_cost' => 6000, 'useful_life_years' => 5,
        ]);
        // Locks everything through the end of the asset's acquisition month only.
        $company->update(['accounting_lock_date' => now()->subMonthsNoOverflow(3)->endOfMonth()->toDateString()]);

        $posted = app(AssetDepreciationService::class)->postCatchUpForCompany($company);

        // The acquisition month itself is locked and skipped; the 3
        // months after it (including this one) still post normally.
        $this->assertSame(3, $posted);
        $this->assertEqualsWithDelta($asset->monthlyDepreciation() * 3, (float) $asset->fresh()->accumulated_depreciation, 0.01);
    }

    public function test_run_depreciation_button_now_calls_the_catch_up(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Laptop', 'acquisition_date' => now()->subMonthsNoOverflow(2)->startOfMonth(),
            'acquisition_cost' => 3000, 'useful_life_years' => 5,
        ]);

        $response = $this->actingAs($owner)->post(route('app.fixed-assets.run-depreciation'));

        $response->assertSessionHas('status');
        $this->assertSame(3, JournalEntry::where('company_id', $company->id)->where('source_type', 'fixed_asset_depreciation')->count());
    }
}
