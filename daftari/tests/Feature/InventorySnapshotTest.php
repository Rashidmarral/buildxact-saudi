<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\InventorySnapshot;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventorySnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InventorySnapshotTest extends TestCase
{
    use RefreshDatabase;

    private function setupStock(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Main']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'sku' => 'W1', 'track_inventory' => true, 'purchase_price' => 10]);
        $other = Item::create(['company_id' => $company->id, 'name' => 'Service-ish', 'track_inventory' => false, 'purchase_price' => 5]);
        ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 8]);
        ItemStock::create(['item_id' => $other->id, 'warehouse_id' => $warehouse->id, 'quantity' => 3]);

        return [$company, $owner, $item, $warehouse];
    }

    public function test_snapshot_stores_tracked_items_only_and_can_be_retaken_for_the_same_day(): void
    {
        [$company, , $item, $warehouse] = $this->setupStock();
        $service = app(InventorySnapshotService::class);

        $this->assertSame(1, $service->take($company));
        ItemStock::where('item_id', $item->id)->update(['quantity' => 12]);
        $this->assertSame(1, $service->take($company));

        $rows = InventorySnapshot::where('company_id', $company->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(12.0, (float) $rows[0]->quantity);
        $this->assertSame(120.0, (float) $rows[0]->value);
        $this->assertSame('Widget', $rows[0]->item_name);
        $this->assertSame($warehouse->id, (int) $rows[0]->warehouse_id);
    }

    public function test_report_as_of_uses_the_closest_earlier_snapshot_and_a_past_date_survives_later_stock_changes(): void
    {
        [$company, $owner, $item] = $this->setupStock();
        $service = app(InventorySnapshotService::class);
        $service->take($company, Carbon::parse('2026-11-30'));
        ItemStock::where('item_id', $item->id)->update(['quantity' => 99]);

        $this->actingAs($owner)->get(route('app.inventory.valuation', ['as_of' => '2026-12-05']))
            ->assertOk()->assertSee('closest earlier')->assertSee('2026-11-30')->assertSee('Widget')->assertDontSee('990');
    }

    public function test_a_date_before_the_first_snapshot_explains_why_nothing_can_be_shown(): void
    {
        [$company, $owner] = $this->setupStock();
        app(InventorySnapshotService::class)->take($company, Carbon::parse('2026-11-30'));

        $this->actingAs($owner)->get(route('app.inventory.valuation', ['as_of' => '2026-06-30']))
            ->assertOk()->assertSee('No stock snapshot exists');
    }

    public function test_future_dates_are_rejected_and_the_snapshot_button_saves_today(): void
    {
        [$company, $owner] = $this->setupStock();

        $this->actingAs($owner)->get(route('app.inventory.valuation', ['as_of' => now()->addDay()->toDateString()]))->assertSessionHasErrors('as_of');

        $this->actingAs($owner)->post(route('app.inventory.snapshot'))->assertRedirect();
        $this->assertSame(1, InventorySnapshot::where('company_id', $company->id)->count());
    }

    public function test_command_snapshots_every_active_company_and_prunes_old_non_month_end_rows(): void
    {
        [$company, , $item, $warehouse] = $this->setupStock();
        foreach (['2025-01-10', '2025-01-31'] as $d) {
            InventorySnapshot::create(['company_id' => $company->id, 'snapshot_date' => $d, 'item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'item_name' => 'Widget', 'quantity' => 1, 'unit_cost' => 1, 'value' => 1]);
        }

        $this->artisan('inventory:snapshot')->assertSuccessful();

        $dates = InventorySnapshot::where('company_id', $company->id)->pluck('snapshot_date')->map->toDateString()->all();
        $this->assertContains(now()->toDateString(), $dates);
        $this->assertContains('2025-01-31', $dates);
        $this->assertNotContains('2025-01-10', $dates);
    }
}
