<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SlowMovingStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_only_stocked_items_that_have_not_sold_inside_the_window(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $w = Warehouse::create(['company_id' => $company->id, 'name' => 'Main', 'is_default' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);

        $make = function (string $name, float $qty, float $cost, string $created = '-300 days') use ($company, $w) {
            $item = Item::create(['company_id' => $company->id, 'name' => $name, 'unit_price' => 10, 'purchase_price' => $cost, 'type' => 'product', 'track_inventory' => true]);
            $item->forceFill(['created_at' => now()->modify($created)])->saveQuietly();
            ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $w->id, 'quantity' => $qty]);

            return $item;
        };
        $dead = $make('Dead stock', 10, 5);
        $recent = $make('Sells fine', 10, 5);
        $new = $make('Brand new', 10, 5, '-5 days');
        $empty = $make('Empty shelf', 0, 5);
        $old = $make('Sold long ago', 4, 50);

        $sell = function (Item $item, string $ago, string $status = 'sent') use ($company, $client) {
            $inv = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'I-'.uniqid(), 'issue_date' => now()->modify($ago), 'due_date' => now(), 'status' => $status, 'currency' => 'SAR', 'subtotal' => 10, 'vat_total' => 0, 'total' => 10, 'discount_type' => 'fixed', 'discount_value' => 0]);
            DB::table('invoice_items')->insert(['invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => 'x', 'quantity' => 1, 'unit_price' => 10, 'created_at' => now(), 'updated_at' => now()]);
        };
        $sell($recent, '-10 days');
        $sell($old, '-200 days');
        $sell($dead, '-5 days', 'draft'); // a draft is not a sale

        $page = $this->actingAs($owner)->get(route('app.inventory.slow-moving', ['days' => 90]))->assertOk();
        $page->assertSee('Dead stock')->assertSee('Sold long ago')->assertSee('Never sold');
        $page->assertDontSee('Sells fine')->assertDontSee('Brand new')->assertDontSee('Empty shelf');
        $page->assertSee('2 item(s)');
    }
}
