<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockCardTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompany(): array
    {
        $company = Company::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Main', 'is_default' => true]);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'sku' => 'W-1', 'unit_price' => 10, 'purchase_price' => 4, 'track_inventory' => true]);

        return [$company, $owner, $warehouse, $item];
    }

    public function test_every_quantity_change_on_a_stock_row_is_logged_with_its_balance(): void
    {
        [$company, , $warehouse, $item] = $this->setupCompany();

        $stock = ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 0]);
        $this->assertSame(0, StockMovement::count(), 'a zero starting row is not a movement');

        $stock->increment('quantity', 10);
        $stock->decrement('quantity', 3);
        $stock->update(['quantity' => 5]);

        $rows = StockMovement::orderBy('id')->get();
        $this->assertSame([10.0, -3.0, -2.0], $rows->pluck('quantity_delta')->all());
        $this->assertSame([10.0, 7.0, 5.0], $rows->pluck('balance_after')->all());
        $this->assertSame($company->id, $rows->first()->company_id);
    }

    public function test_a_change_that_does_not_touch_quantity_is_not_logged(): void
    {
        [, , $warehouse, $item] = $this->setupCompany();
        $stock = ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 4]);
        $before = StockMovement::count();

        $stock->update(['low_stock_notified_at' => now()]);

        $this->assertSame($before, StockMovement::count());
    }

    public function test_the_card_shows_movements_with_a_running_balance_and_the_untracked_opening(): void
    {
        [, $owner, $warehouse, $item] = $this->setupCompany();

        // 20 on hand before logging existed (no movement row for it).
        \Illuminate\Support\Facades\DB::table('item_stocks')->insert([
            'company_id' => $owner->company_id, 'item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 20, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $stock = ItemStock::first();
        $stock->increment('quantity', 5);
        $stock->decrement('quantity', 8);

        $response = $this->get(route('app.inventory.stock-card', ['item_id' => $item->id]));

        $response->assertOk()->assertSee('Widget');
        $this->assertSame(20.0, $response->viewData('opening'));
        $this->assertSame(17.0, $response->viewData('closing'));
        $this->assertSame([25.0, 17.0], $response->viewData('rows')->pluck('balance')->all());
    }

    public function test_movements_before_the_period_roll_into_the_opening_balance(): void
    {
        [, $owner, $warehouse, $item] = $this->setupCompany();
        $stock = ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 0]);
        $stock->increment('quantity', 10);
        StockMovement::query()->update(['created_at' => now()->subDays(200)]);
        $stock->increment('quantity', 4);

        $response = $this->get(route('app.inventory.stock-card', ['item_id' => $item->id]));

        $this->assertSame(10.0, $response->viewData('opening'));
        $this->assertSame(14.0, $response->viewData('closing'));
        $this->assertCount(1, $response->viewData('rows'));
    }

    public function test_the_card_never_shows_another_companys_movements(): void
    {
        [, , $warehouse, $item] = $this->setupCompany();
        $stock = ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 0]);
        $stock->increment('quantity', 9);

        $other = Company::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $outsider = User::factory()->create(['role' => 'owner', 'company_id' => $other->id, 'status' => 'active']);

        $response = $this->actingAs($outsider)->get(route('app.inventory.stock-card', ['item_id' => $item->id]));

        $response->assertOk();
        $this->assertNull($response->viewData('item'));
        $this->assertSame(0, $response->viewData('rows')->count());
    }

    public function test_csv_export_lists_the_movements(): void
    {
        [, , $warehouse, $item] = $this->setupCompany();
        $stock = ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'quantity' => 0]);
        $stock->increment('quantity', 6);

        $response = $this->get(route('app.inventory.stock-card', ['item_id' => $item->id, 'export' => 'csv']));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('6', $response->streamedContent());
    }

    public function test_route_names_map_to_friendly_labels(): void
    {
        $this->assertSame('Sales invoice', \App\Services\Inventory\StockMovementRecorder::label('app.invoices.send'));
        $this->assertSame('Stock adjustment', \App\Services\Inventory\StockMovementRecorder::label('app.stock-adjustments.store'));
        $this->assertSame('POS sale', \App\Services\Inventory\StockMovementRecorder::label('app.pos.checkout'));
        $this->assertSame('Stock update', \App\Services\Inventory\StockMovementRecorder::label(null));
        $this->assertSame('Stock update', \App\Services\Inventory\StockMovementRecorder::label('app.something.else'));
    }
}
