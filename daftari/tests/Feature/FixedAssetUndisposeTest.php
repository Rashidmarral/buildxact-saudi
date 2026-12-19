<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Found while auditing the app against an external accounts review:
 * amend() already lets you correct an asset's acquisition facts after
 * the fact, but nothing covered the disposal side — a Fixed Asset
 * marked disposed (the wrong asset, or the wrong date/proceeds) had no
 * way back at all. The disposal posting carries its own clean
 * source_type/source_id, so undispose() reuses the exact same
 * deletePosting()-then-restore pattern amend() already relies on.
 */
class FixedAssetUndisposeTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Undispose Co.', 'slug' => 'undispose-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeAsset(User $owner): FixedAsset
    {
        return FixedAsset::create([
            'company_id' => $owner->company_id, 'asset_code' => 'FA-001', 'name' => 'Delivery Van',
            'acquisition_date' => now()->subYear()->toDateString(), 'acquisition_cost' => 50000,
            'useful_life_years' => 5, 'accumulated_depreciation' => 10000, 'status' => 'active',
        ]);
    }

    public function test_undoing_a_disposal_reverses_the_ledger_entry_and_restores_active_status(): void
    {
        $owner = $this->makeOwner();
        $asset = $this->makeAsset($owner);

        $this->actingAs($owner)->post(route('app.fixed-assets.dispose', $asset), [
            'disposed_at' => now()->toDateString(), 'disposal_proceeds' => 30000,
        ])->assertRedirect();
        $this->assertSame('disposed', $asset->fresh()->status);

        $this->actingAs($owner)->post(route('app.fixed-assets.undispose', $asset))->assertRedirect();

        $asset->refresh();
        $this->assertSame('active', $asset->status);
        $this->assertNull($asset->disposed_at);
        $this->assertNull($asset->disposal_proceeds);
        $this->assertSame(10000.0, (float) $asset->accumulated_depreciation, 'accumulated depreciation is untouched by undoing the disposal');
        $this->assertSame(0, JournalEntry::where('source_type', 'fixed_asset_disposal')->where('source_id', $asset->id)->count());

        $log = AuditLog::where('action', 'fixed_asset.undispose')->where('subject_id', $asset->id)->first();
        $this->assertNotNull($log);
    }

    public function test_undoing_a_disposal_allows_disposing_it_again_afterward(): void
    {
        $owner = $this->makeOwner();
        $asset = $this->makeAsset($owner);

        $this->actingAs($owner)->post(route('app.fixed-assets.dispose', $asset), [
            'disposed_at' => now()->toDateString(), 'disposal_proceeds' => 30000,
        ]);
        $this->actingAs($owner)->post(route('app.fixed-assets.undispose', $asset));

        $response = $this->actingAs($owner)->post(route('app.fixed-assets.dispose', $asset->fresh()), [
            'disposed_at' => now()->toDateString(), 'disposal_proceeds' => 32000,
        ]);

        $response->assertRedirect();
        $asset->refresh();
        $this->assertSame('disposed', $asset->status);
        $this->assertEqualsWithDelta(32000.0, (float) $asset->disposal_proceeds, 0.01);
        $this->assertSame(1, JournalEntry::where('source_type', 'fixed_asset_disposal')->where('source_id', $asset->id)->count());
    }

    public function test_undoing_an_asset_that_was_never_disposed_is_refused(): void
    {
        $owner = $this->makeOwner();
        $asset = $this->makeAsset($owner);

        $this->actingAs($owner)->post(route('app.fixed-assets.undispose', $asset))->assertNotFound();

        $this->assertSame('active', $asset->fresh()->status);
    }
}
