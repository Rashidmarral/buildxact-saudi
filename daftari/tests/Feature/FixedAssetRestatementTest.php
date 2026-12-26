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

class FixedAssetRestatementTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAsset(): array
    {
        $company = Company::create(['name' => 'Restate Co.', 'slug' => 'restate-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'asset_code' => 'FA-1', 'name' => 'Server', 'account_id' => AccountMapping::resolve($company->id, 'FIXED_ASSETS_DEFAULT')->id,
            'acquisition_date' => now()->subMonths(3)->startOfMonth()->toDateString(), 'acquisition_cost' => 20000,
            'salvage_value' => 0, 'useful_life_years' => 5, 'status' => 'active',
        ]);
        app(\App\Services\Accounting\FixedAssetLifecycleService::class)->amend($asset, ['acquisition_cost' => 20000, 'acquisition_date' => $asset->acquisition_date->toDateString()]);
        $this->actingAs($owner);
        app(AssetDepreciationService::class)->postCatchUpForCompany($company);

        return [$company, $owner, $asset->fresh()];
    }

    private function payload(FixedAsset $a, array $over = []): array
    {
        return array_merge([
            'name' => $a->name, 'acquisition_date' => $a->acquisition_date->toDateString(), 'acquisition_cost' => '15000',
            'salvage_value' => '0', 'useful_life_years' => 5, 'depreciation_method' => 'straight_line',
        ], $over);
    }

    public function test_correcting_the_cost_after_depreciation_posts_one_adjustment_and_catches_up(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $months = JournalEntry::where('source_type', 'fixed_asset_depreciation')->count();
        $this->assertGreaterThanOrEqual(3, $months);
        $this->assertEqualsWithDelta(round(20000 / 60, 2) * $months, (float) $asset->accumulated_depreciation, 0.01);

        $before = JournalEntry::count();
        $this->put(route('app.fixed-assets.update', $asset), $this->payload($asset))->assertSessionHasNoErrors();

        $asset->refresh();
        $this->assertSame('15000.00', (string) $asset->acquisition_cost);
        $this->assertEqualsWithDelta(round(15000 / 60, 2) * $months, (float) $asset->accumulated_depreciation, 0.01);
        $this->assertSame($before + 1, JournalEntry::count());

        $adj = JournalEntry::where('source_type', 'fixed_asset_restatement')->firstOrFail();
        $this->assertSame(round($adj->lines->sum('debit'), 2), round($adj->lines->sum('credit'), 2));
        // Past depreciation entries were not touched.
        $this->assertSame($months, JournalEntry::where('source_type', 'fixed_asset_depreciation')->count());
    }

    public function test_future_depreciation_uses_the_corrected_figures(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $this->put(route('app.fixed-assets.update', $asset), $this->payload($asset));
        $this->assertSame(250.0, $asset->fresh()->monthlyDepreciation());
    }

    public function test_acquisition_date_cannot_change_once_depreciated(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $this->put(route('app.fixed-assets.update', $asset), $this->payload($asset, ['acquisition_date' => now()->subYear()->toDateString()]))->assertSessionHasErrors('asset');
        $this->assertSame('20000.00', (string) $asset->fresh()->acquisition_cost);
    }

    public function test_locked_period_refuses_and_changes_nothing(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $company->update(['accounting_lock_date' => now()->addDay()->toDateString()]);
        $this->put(route('app.fixed-assets.update', $asset), $this->payload($asset))->assertSessionHasErrors('asset');
        $this->assertSame('20000.00', (string) $asset->fresh()->acquisition_cost);
        $this->assertSame(0, JournalEntry::where('source_type', 'fixed_asset_restatement')->count());
    }

    public function test_the_edit_page_no_longer_claims_correction_is_unavailable_after_depreciation(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();

        $page = $this->get(route('app.fixed-assets.edit', $asset))->assertOk();

        $page->assertDontSee('Only available before any depreciation has been posted');
        $page->assertDontSee('Registering an asset posts its acquisition cost');   // the create-page text must not leak onto an edit page
        $page->assertSee('ONE correcting journal');
    }

    public function test_before_any_depreciation_the_edit_page_explains_what_changes_once_it_runs(): void
    {
        $company = Company::create(['name' => 'Fresh Co.', 'slug' => 'fresh-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'asset_code' => 'FA-9', 'name' => 'Press', 'account_id' => AccountMapping::resolve($company->id, 'FIXED_ASSETS_DEFAULT')->id,
            'acquisition_date' => now()->toDateString(), 'acquisition_cost' => 5000, 'salvage_value' => 0, 'useful_life_years' => 5, 'status' => 'active',
        ]);

        $this->actingAs($owner)->get(route('app.fixed-assets.edit', $asset))->assertOk()
            ->assertSee('rebuilds the acquisition journal entry from scratch')
            ->assertSee('Once depreciation has been posted, a correction posts one adjusting entry instead')
            ->assertDontSee('ONE correcting journal');
    }

    public function test_edit_page_is_reachable_after_depreciation(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $this->get(route('app.fixed-assets.edit', $asset))->assertOk()->assertSee('ONE correcting journal');
        $this->get(route('app.fixed-assets.show', $asset))->assertSee(route('app.fixed-assets.edit', $asset), false);
    }
}
