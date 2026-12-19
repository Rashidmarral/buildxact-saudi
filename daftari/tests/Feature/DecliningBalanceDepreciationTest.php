<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\AssetDepreciationService;
use App\Services\Audit\CompanyAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Automated fixed-asset depreciation with multiple methods" —
 * depreciation_method has been a real column since this register's very
 * first migration, reserved for exactly this, but nothing ever read it;
 * every asset depreciated straight-line regardless of its value. Adds
 * the standard 200% (double) declining-balance method, applied monthly
 * against the asset's CURRENT net book value.
 */
class DecliningBalanceDepreciationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Declining Balance Co.', 'slug' => 'decbal-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    public function test_the_first_months_charge_is_the_200_percent_rate_against_the_full_cost(): void
    {
        $company = $this->makeCompany();
        // 5-year life -> 40%/year double-declining rate -> 40%/12 per month.
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Delivery Van', 'acquisition_date' => now()->startOfMonth(),
            'acquisition_cost' => 12000, 'useful_life_years' => 5, 'depreciation_method' => 'declining_balance',
        ]);

        $this->assertEqualsWithDelta(12000 * 0.4 / 12, $asset->monthlyDepreciation(), 0.01);
    }

    public function test_each_subsequent_month_charges_less_as_net_book_value_shrinks(): void
    {
        $company = $this->makeCompany();
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Delivery Van', 'acquisition_date' => now()->subMonthsNoOverflow(2)->startOfMonth(),
            'acquisition_cost' => 12000, 'useful_life_years' => 5, 'depreciation_method' => 'declining_balance',
        ]);

        $firstMonth = $asset->monthlyDepreciation();
        $asset->increment('accumulated_depreciation', $firstMonth);
        $secondMonth = $asset->fresh()->monthlyDepreciation();

        $this->assertLessThan($firstMonth, $secondMonth, 'Declining balance must charge less each month as NBV shrinks.');
        $this->assertEqualsWithDelta(($asset->acquisition_cost - $firstMonth) * 0.4 / 12, $secondMonth, 0.01);
    }

    public function test_it_never_depreciates_below_the_salvage_value(): void
    {
        $company = $this->makeCompany();
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Old Laptop', 'acquisition_date' => now()->subMonthsNoOverflow(1)->startOfMonth(),
            'acquisition_cost' => 1000, 'salvage_value' => 950, 'useful_life_years' => 1, 'depreciation_method' => 'declining_balance',
        ]);

        // 200%/1-year rate would want to charge ~16.67/month on 1000 —
        // but only 50 of depreciable base (1000-950) exists at all.
        $this->assertEqualsWithDelta(50.0, $asset->monthlyDepreciation(), 0.01);
    }

    public function test_the_catch_up_service_posts_correct_shrinking_amounts_across_several_months(): void
    {
        $company = $this->makeCompany();
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Delivery Van', 'acquisition_date' => now()->subMonthsNoOverflow(2)->startOfMonth(),
            'acquisition_cost' => 12000, 'useful_life_years' => 5, 'depreciation_method' => 'declining_balance',
        ]);

        $posted = app(AssetDepreciationService::class)->postCatchUpForCompany($company);

        $this->assertSame(3, $posted);
        $month1 = round(12000 * 0.4 / 12, 2);
        $month2 = round((12000 - $month1) * 0.4 / 12, 2);
        $month3 = round((12000 - $month1 - $month2) * 0.4 / 12, 2);
        $this->assertEqualsWithDelta($month1 + $month2 + $month3, (float) $asset->fresh()->accumulated_depreciation, 0.02);
        $this->assertSame(3, JournalEntry::where('company_id', $company->id)->where('source_type', 'fixed_asset_depreciation')->count());
    }

    public function test_a_straight_line_asset_is_completely_unaffected(): void
    {
        $company = $this->makeCompany();
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Office Desk', 'acquisition_date' => now()->subMonthsNoOverflow(3)->startOfMonth(),
            'acquisition_cost' => 6000, 'useful_life_years' => 5,
        ]);

        // Eloquent's in-memory model after create() only ever reflects
        // what was explicitly filled, not the DB schema's own DEFAULT
        // 'straight_line' applied server-side during the INSERT.
        $this->assertSame('straight_line', $asset->fresh()->depreciation_method);
        $this->assertEqualsWithDelta(6000 / 60, $asset->monthlyDepreciation(), 0.01);

        $posted = app(AssetDepreciationService::class)->postCatchUpForCompany($company);
        $this->assertSame(4, $posted);
        $this->assertEqualsWithDelta($asset->monthlyDepreciation() * 4, (float) $asset->fresh()->accumulated_depreciation, 0.01);
    }

    public function test_the_accounting_health_check_correctly_recognizes_a_caught_up_declining_balance_asset(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Delivery Van', 'acquisition_date' => now()->subMonthsNoOverflow(4)->startOfMonth(),
            'acquisition_cost' => 12000, 'useful_life_years' => 5, 'depreciation_method' => 'declining_balance',
        ]);

        app(AssetDepreciationService::class)->postCatchUpForCompany($company);

        $checklist = app(CompanyAuditService::class)->closingChecklist($company, now()->startOfMonth(), now());
        $check = $checklist->firstWhere('key', 'depreciation_posted');

        $this->assertNotNull($check);
        $this->assertTrue($check['ok'], 'A fully caught-up declining-balance asset must not be flagged as behind schedule.');
    }

    public function test_depreciation_method_can_be_set_when_creating_an_asset(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $this->actingAs($owner)->post(route('app.fixed-assets.store'), [
            'name' => 'Delivery Van', 'acquisition_date' => now()->toDateString(), 'acquisition_cost' => 12000,
            'useful_life_years' => 5, 'depreciation_method' => 'declining_balance',
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame('declining_balance', FixedAsset::where('company_id', $company->id)->first()->depreciation_method);
    }
}
