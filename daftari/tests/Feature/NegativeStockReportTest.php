<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NegativeStockReportTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $warehouse = Warehouse::forceCreate(['company_id' => $company->id, 'name' => 'Main', 'is_default' => true]);

        return [$company, $owner, $warehouse];
    }

    private function stock(Company $c, Warehouse $w, string $name, float $qty, bool $tracked = true): void
    {
        $item = Item::forceCreate(['company_id' => $c->id, 'name' => $name, 'unit_price' => 20, 'purchase_price' => 10, 'track_inventory' => $tracked, 'is_active' => true]);
        ItemStock::forceCreate(['company_id' => $c->id, 'item_id' => $item->id, 'warehouse_id' => $w->id, 'quantity' => $qty]);
    }

    public function test_lists_only_tracked_items_below_zero_and_exports(): void
    {
        [$company, $owner, $warehouse] = $this->world();
        $this->stock($company, $warehouse, 'Below zero', -4);
        $this->stock($company, $warehouse, 'Fine', 6);
        $this->stock($company, $warehouse, 'Untracked negative', -9, false);

        $this->actingAs($owner)->get(route('app.inventory.negative-stock'))
            ->assertOk()->assertSee('Below zero')->assertDontSee('Fine')->assertDontSee('Untracked negative');

        $csv = $this->actingAs($owner)->get(route('app.inventory.negative-stock', ['export' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('Below zero', $csv->streamedContent());
    }

    public function test_empty_state_and_company_isolation(): void
    {
        [$company, $owner, $warehouse] = $this->world();
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $otherWh = Warehouse::forceCreate(['company_id' => $other->id, 'name' => 'W', 'is_default' => true]);
        $this->stock($other, $otherWh, 'Foreign negative', -3);

        $this->actingAs($owner)->get(route('app.inventory.negative-stock'))
            ->assertOk()->assertSee('No item has negative stock.')->assertDontSee('Foreign negative');
    }
}
