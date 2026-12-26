<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\DeliveryNote;
use App\Models\Item;
use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesOrderDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(bool $enabled = true): array
    {
        $company = Company::create(['name' => 'DN Co.', 'slug' => 'dn-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'delivery_from_orders_enabled' => $enabled]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Cli', 'client_code' => 'C1']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'unit_price' => 100, 'vat_rate' => 15, 'is_active' => true, 'type' => 'product']);
        $this->actingAs($owner);

        $this->post(route('app.sales-orders.store'), [
            'client_id' => $client->id, 'order_date' => now()->toDateString(),
            'items' => [['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 10, 'unit_price' => 100, 'vat_rate' => 15]],
        ])->assertSessionHasNoErrors();
        $order = SalesOrder::firstOrFail();
        $this->post(route('app.sales-orders.confirm', $order))->assertRedirect();

        return [$company, $owner, $order->fresh()->load('items')];
    }

    private function deliver(SalesOrder $order, $qty)
    {
        return $this->post(route('app.delivery-notes.store'), [
            'sales_order_id' => $order->id, 'issue_date' => now()->toDateString(),
            'items' => [['sales_order_item_id' => $order->items->first()->id, 'quantity' => $qty]],
        ]);
    }

    public function test_it_is_off_by_default_and_hidden(): void
    {
        [, , $order] = $this->setUpAll(false);

        $this->get(route('app.sales-orders.show', $order))->assertOk()->assertDontSee('Create delivery note');
        $this->get(route('app.delivery-notes.create', ['sales_order_id' => $order->id]))->assertNotFound();
        $this->deliver($order, 3)->assertNotFound();
        $this->assertSame(0, DeliveryNote::count());
    }

    public function test_partial_deliveries_track_the_remaining_quantity(): void
    {
        [, , $order] = $this->setUpAll();

        $this->get(route('app.sales-orders.show', $order))->assertOk()->assertSee('Create delivery note');
        $this->get(route('app.delivery-notes.create', ['sales_order_id' => $order->id]))->assertOk()->assertSee($order->order_number);

        $this->deliver($order, 4)->assertSessionHasNoErrors();
        $line = $order->items->first()->fresh();
        $this->assertEquals(4.0, $line->deliveredQuantity());
        $this->assertEquals(6.0, $line->remainingToDeliver());

        $note = DeliveryNote::firstOrFail();
        $this->assertSame($order->id, $note->sales_order_id);
        $this->assertNull($note->invoice_id);
        $this->get(route('app.delivery-notes.show', $note))->assertOk()->assertSee($order->order_number);

        $this->deliver($order, 6)->assertSessionHasNoErrors();
        $this->assertEquals(0.0, $line->fresh()->remainingToDeliver());
    }

    public function test_it_blocks_delivering_more_than_was_ordered(): void
    {
        [, , $order] = $this->setUpAll();
        $this->deliver($order, 7)->assertSessionHasNoErrors();

        $this->deliver($order, 4)->assertSessionHasErrors('items');
        $this->assertSame(1, DeliveryNote::count());
    }

    public function test_a_cancelled_delivery_note_frees_the_quantity(): void
    {
        [, , $order] = $this->setUpAll();
        $this->deliver($order, 10)->assertSessionHasNoErrors();
        $note = DeliveryNote::firstOrFail();

        $this->post(route('app.delivery-notes.cancel', $note), ['cancellation_reason' => 'Wrong goods'])->assertSessionHasNoErrors();

        $this->assertEquals(10.0, $order->items->first()->fresh()->remainingToDeliver());
    }

    public function test_an_order_with_live_delivery_notes_cannot_be_cancelled(): void
    {
        [, , $order] = $this->setUpAll();
        $this->deliver($order, 2)->assertSessionHasNoErrors();

        $this->post(route('app.sales-orders.cancel', $order))->assertSessionHasErrors('order');
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_a_draft_order_cannot_be_delivered_and_a_zero_quantity_is_refused(): void
    {
        [, , $order] = $this->setUpAll();
        $this->deliver($order, 0)->assertSessionHasErrors('items');

        $order->update(['status' => 'cancelled']);
        $this->deliver($order->fresh()->load('items'), 1)->assertSessionHasErrors('items');
        $this->assertSame(0, DeliveryNote::count());
    }

    public function test_another_companys_order_is_not_reachable(): void
    {
        [, , $order] = $this->setUpAll();
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'delivery_from_orders_enabled' => true]);
        $stranger = User::factory()->create(['role' => 'owner', 'company_id' => $other->id, 'status' => 'active']);

        $this->actingAs($stranger)->get(route('app.delivery-notes.create', ['sales_order_id' => $order->id]))->assertNotFound();
        $this->actingAs($stranger)->post(route('app.delivery-notes.store'), [
            'sales_order_id' => $order->id, 'issue_date' => now()->toDateString(),
            'items' => [['sales_order_item_id' => $order->items->first()->id, 'quantity' => 1]],
        ])->assertSessionHasErrors();
        $this->assertSame(0, DeliveryNote::withoutGlobalScopes()->count());
    }
}
