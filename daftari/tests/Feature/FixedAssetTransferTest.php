<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\FixedAssetTransfer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FixedAssetTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_transfer_moves_the_asset_keeps_history_and_rejects_bad_targets(): void
    {
        $company = Company::create(['name' => 'T Co', 'slug' => 't-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $a = Branch::create(['company_id' => $company->id, 'name' => 'Riyadh']);
        $b = Branch::create(['company_id' => $company->id, 'name' => 'Jeddah']);
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = Branch::create(['company_id' => $other->id, 'name' => 'Elsewhere']);

        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Crane', 'branch_id' => $a->id, 'acquisition_date' => '2025-01-01',
            'acquisition_cost' => 10000, 'salvage_value' => 0, 'useful_life_years' => 5, 'status' => 'active',
        ]);

        $this->post(route('app.fixed-assets.transfer', $asset), ['to_branch_id' => $b->id, 'transferred_at' => now()->toDateString(), 'reason' => 'Project'])
            ->assertRedirect(route('app.fixed-assets.show', $asset));

        $this->assertSame($b->id, $asset->fresh()->branch_id);
        $t = FixedAssetTransfer::firstOrFail();
        $this->assertSame([$a->id, $b->id, 'Project'], [$t->from_branch_id, $t->to_branch_id, $t->reason]);
        $this->get(route('app.fixed-assets.show', $asset))->assertOk()->assertSee('Riyadh')->assertSee('Jeddah');

        // Same branch, another company's branch, and a future date are all refused.
        $this->post(route('app.fixed-assets.transfer', $asset), ['to_branch_id' => $b->id, 'transferred_at' => now()->toDateString()])->assertSessionHasErrors('transfer');
        $this->post(route('app.fixed-assets.transfer', $asset), ['to_branch_id' => $foreign->id, 'transferred_at' => now()->toDateString()])->assertSessionHasErrors('to_branch_id');
        $this->post(route('app.fixed-assets.transfer', $asset), ['to_branch_id' => $a->id, 'transferred_at' => now()->addDay()->toDateString()])->assertSessionHasErrors('transferred_at');
        $this->assertSame(1, FixedAssetTransfer::count());

        // A disposed asset cannot be transferred.
        $asset->update(['status' => 'disposed']);
        $this->post(route('app.fixed-assets.transfer', $asset), ['to_branch_id' => $a->id, 'transferred_at' => now()->toDateString()])->assertNotFound();
    }
}
