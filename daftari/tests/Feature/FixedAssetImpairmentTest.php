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

class FixedAssetImpairmentTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAsset(): array
    {
        $company = Company::create(['name' => 'Imp Co.', 'slug' => 'imp-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'asset_code' => 'FA-1', 'name' => 'Machine', 'account_id' => AccountMapping::resolve($company->id, 'FIXED_ASSETS_DEFAULT')->id,
            'acquisition_date' => now()->subMonths(2)->startOfMonth()->toDateString(), 'acquisition_cost' => 12000,
            'salvage_value' => 0, 'useful_life_years' => 1, 'status' => 'active',
        ]);
        $this->actingAs($owner);
        app(AssetDepreciationService::class)->postCatchUpForCompany($company);

        return [$company, $owner, $asset->fresh()];
    }

    public function test_write_down_posts_one_entry_and_spreads_the_rest_over_the_remaining_life(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $months = JournalEntry::where('source_type', 'fixed_asset_depreciation')->count();
        $nbvBefore = $asset->netBookValue();

        $this->post(route('app.fixed-assets.impair', $asset), [
            'impairment_amount' => '2000', 'impairment_date' => now()->toDateString(), 'impairment_reason' => 'Water damage',
        ])->assertSessionHasNoErrors();

        $asset->refresh();
        $this->assertEqualsWithDelta($nbvBefore - 2000, $asset->netBookValue(), 0.01);
        $this->assertSame('2000.00', (string) $asset->impairment_total);
        $entry = JournalEntry::where('source_type', 'fixed_asset_impairment')->firstOrFail();
        $this->assertSame(round($entry->lines->sum('debit'), 2), round($entry->lines->sum('credit'), 2));
        // Remaining depreciable amount is spread over the remaining months.
        $this->assertEqualsWithDelta($asset->remainingDepreciable() / (12 - $months), $asset->monthlyDepreciation(), 0.01);
    }

    public function test_write_down_cannot_exceed_net_book_value(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $this->post(route('app.fixed-assets.impair', $asset), [
            'impairment_amount' => '999999', 'impairment_date' => now()->toDateString(), 'impairment_reason' => 'x',
        ])->assertSessionHasErrors('impairment');
        $this->assertSame(0, JournalEntry::where('source_type', 'fixed_asset_impairment')->count());
    }

    public function test_locked_period_refuses(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $company->update(['accounting_lock_date' => now()->addDay()->toDateString()]);
        $this->post(route('app.fixed-assets.impair', $asset), [
            'impairment_amount' => '500', 'impairment_date' => now()->toDateString(), 'impairment_reason' => 'x',
        ])->assertSessionHasErrors('impairment');
        $this->assertSame('0.00', (string) $asset->fresh()->impairment_total);
    }

    public function test_cost_restatement_is_refused_after_an_impairment(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $this->post(route('app.fixed-assets.impair', $asset), ['impairment_amount' => '500', 'impairment_date' => now()->toDateString(), 'impairment_reason' => 'x']);
        $this->put(route('app.fixed-assets.update', $asset->fresh()), [
            'name' => 'Machine', 'acquisition_date' => $asset->acquisition_date->toDateString(), 'acquisition_cost' => '9000', 'salvage_value' => 0, 'useful_life_years' => 1, 'depreciation_method' => 'straight_line',
        ])->assertSessionHasErrors('asset');
    }

    public function test_disposal_after_impairment_uses_the_written_down_value(): void
    {
        [$company, $owner, $asset] = $this->setUpAsset();
        $this->post(route('app.fixed-assets.impair', $asset), ['impairment_amount' => '1000', 'impairment_date' => now()->toDateString(), 'impairment_reason' => 'x']);
        $asset->refresh();
        $nbv = $asset->netBookValue();
        $this->post(route('app.fixed-assets.dispose', $asset), ['disposed_at' => now()->toDateString(), 'disposal_proceeds' => (string) $nbv])->assertSessionHasNoErrors();
        $this->assertSame('disposed', $asset->fresh()->status);
    }
}
