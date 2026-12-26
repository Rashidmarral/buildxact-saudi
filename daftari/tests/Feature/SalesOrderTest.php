<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesOrderTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'SO Co.', 'slug' => 'so-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Cli', 'client_code' => 'C1']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'unit_price' => 100, 'vat_rate' => 15, 'is_active' => true, 'type' => 'product']);

        return [$company, $owner, $client, $item];
    }

    private function makeConfirmed($client, $item): SalesOrder
    {
        $this->post(route('app.sales-orders.store'), [
            'client_id' => $client->id, 'order_date' => now()->toDateString(), 'customer_po' => 'PO-77',
            'items' => [['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 10, 'unit_price' => 100, 'vat_rate' => 15]],
        ])->assertSessionHasNoErrors();
        $order = SalesOrder::firstOrFail();
        $this->post(route('app.sales-orders.confirm', $order))->assertRedirect();

        return $order->fresh();
    }

    public function test_create_confirm_and_totals(): void
    {
        [$company, $owner, $client, $item] = $this->setUpAll();
        $this->actingAs($owner);
        $order = $this->makeConfirmed($client, $item);

        $this->assertSame('SO-00001', $order->order_number);
        $this->assertSame('confirmed', $order->status);
        $this->assertSame('1150.00', (string) $order->total);
        $this->get(route('app.sales-orders.index'))->assertOk()->assertSee('SO-00001');
        $this->get(route('app.sales-orders.show', $order))->assertOk()->assertSee('PO-77');
    }

    public function test_invoicing_in_parts_tracks_remaining_and_blocks_over_invoicing(): void
    {
        [$company, $owner, $client, $item] = $this->setUpAll();
        $this->actingAs($owner);
        $order = $this->makeConfirmed($client, $item);
        $line = $order->items->first();

        $this->post(route('app.sales-orders.invoice', $order), ['qty' => [$line->id => '4']])->assertSessionHasNoErrors();
        $invoice = Invoice::firstOrFail();
        $this->assertSame('draft', $invoice->status);
        $this->assertSame($order->id, $invoice->sales_order_id);
        $this->assertSame('460.00', number_format((float) $invoice->total, 2, '.', ''));
        $this->assertSame(6.0, $line->fresh()->remainingQuantity());
        $this->assertSame('partially_invoiced', $order->fresh()->load('items')->fulfilmentStatus());

        $this->post(route('app.sales-orders.invoice', $order), ['qty' => [$line->id => '7']])->assertSessionHasErrors('qty');
        $this->post(route('app.sales-orders.invoice', $order), ['qty' => [$line->id => '6']])->assertSessionHasNoErrors();
        $this->assertSame('invoiced', $order->fresh()->load('items')->fulfilmentStatus());
    }

    public function test_cancelled_invoice_frees_the_quantity_and_order_with_invoices_cannot_be_cancelled(): void
    {
        [$company, $owner, $client, $item] = $this->setUpAll();
        $this->actingAs($owner);
        $order = $this->makeConfirmed($client, $item);
        $line = $order->items->first();
        $this->post(route('app.sales-orders.invoice', $order), ['qty' => [$line->id => '10']]);

        $this->post(route('app.sales-orders.cancel', $order))->assertSessionHasErrors('order');

        Invoice::firstOrFail()->update(['status' => 'cancelled']);
        $this->assertSame(10.0, $line->fresh()->remainingQuantity());
        $this->post(route('app.sales-orders.cancel', $order))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_only_draft_orders_are_editable_and_drafts_cannot_be_invoiced(): void
    {
        [$company, $owner, $client, $item] = $this->setUpAll();
        $this->actingAs($owner);
        $order = $this->makeConfirmed($client, $item);
        $this->get(route('app.sales-orders.edit', $order))->assertNotFound();

        $this->post(route('app.sales-orders.store'), [
            'client_id' => $client->id, 'order_date' => now()->toDateString(),
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 50, 'vat_rate' => 15]],
        ]);
        $draft = SalesOrder::where('order_number', 'SO-00002')->firstOrFail();
        $this->post(route('app.sales-orders.invoice', $draft), ['qty' => [1 => '1']])->assertNotFound();
        $this->put(route('app.sales-orders.update', $draft), [
            'client_id' => $client->id, 'order_date' => now()->toDateString(),
            'items' => [['description' => 'Service', 'quantity' => 2, 'unit_price' => 50, 'vat_rate' => 15]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('115.00', (string) $draft->fresh()->total);
    }

    public function test_orders_are_company_scoped(): void
    {
        [$company, $owner, $client, $item] = $this->setUpAll();
        $this->actingAs($owner);
        $this->makeConfirmed($client, $item);

        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $otherUser = User::factory()->create(['role' => 'owner', 'company_id' => $other->id, 'status' => 'active']);
        $this->actingAs($otherUser)->get(route('app.sales-orders.index'))->assertOk()->assertDontSee('SO-00001');
    }
}
