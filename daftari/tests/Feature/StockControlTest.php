<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockControlTest extends TestCase
{
    use RefreshDatabase;

    private function setup_(string $mode, float $onHand = 10): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'stock_control' => $mode]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $w = Warehouse::create(['company_id' => $company->id, 'name' => 'Main', 'is_default' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Pump', 'unit_price' => 100, 'purchase_price' => 50, 'type' => 'product', 'track_inventory' => true, 'vat_rate' => 15]);
        ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $w->id, 'quantity' => $onHand]);

        return [$company, $owner, $w, $client, $item];
    }

    private function draftInvoice(Company $company, Client $client, Warehouse $w, Item $item, float $qty, ?int $orderId = null, ?int $soItemId = null): Invoice
    {
        $inv = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'warehouse_id' => $w->id, 'sales_order_id' => $orderId, 'invoice_number' => 'I-'.uniqid(), 'issue_date' => now(), 'due_date' => now()->addDays(30), 'status' => 'draft', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => $qty * 100, 'vat_total' => $qty * 15, 'total' => $qty * 115, 'discount_type' => 'fixed', 'discount_value' => 0]);
        InvoiceItem::create(['invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => 'Pump', 'quantity' => $qty, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => $qty * 15, 'line_total' => $qty * 100, 'sales_order_item_id' => $soItemId]);

        return $inv;
    }

    public function test_block_mode_refuses_a_send_that_exceeds_stock(): void
    {
        [$company, $owner, $w, $client, $item] = $this->setup_('block', 10);
        $inv = $this->draftInvoice($company, $client, $w, $item, 15);

        $this->actingAs($owner)->post(route('app.invoices.send', $inv))->assertSessionHas('error');
        $this->assertSame('draft', $inv->fresh()->status);
        $this->assertEquals(10, ItemStock::first()->quantity);
    }

    public function test_block_mode_allows_a_send_within_stock(): void
    {
        [$company, $owner, $w, $client, $item] = $this->setup_('block', 10);
        $inv = $this->draftInvoice($company, $client, $w, $item, 6);

        $this->actingAs($owner)->post(route('app.invoices.send', $inv));
        $this->assertSame('sent', $inv->fresh()->status);
        $this->assertEquals(4, ItemStock::first()->quantity);
    }

    public function test_warn_mode_sends_but_flashes_a_warning(): void
    {
        [$company, $owner, $w, $client, $item] = $this->setup_('warn', 10);
        $inv = $this->draftInvoice($company, $client, $w, $item, 15);

        $this->actingAs($owner)->post(route('app.invoices.send', $inv))->assertSessionHas('warning');
        $this->assertSame('sent', $inv->fresh()->status);
    }

    public function test_off_mode_never_checks(): void
    {
        [$company, $owner, $w, $client, $item] = $this->setup_('off', 10);
        $inv = $this->draftInvoice($company, $client, $w, $item, 15);

        $this->actingAs($owner)->post(route('app.invoices.send', $inv))->assertSessionMissing('error')->assertSessionMissing('warning');
        $this->assertSame('sent', $inv->fresh()->status);
    }

    public function test_confirmed_sales_orders_reserve_stock_against_other_customers(): void
    {
        [$company, $owner, $w, $client, $item] = $this->setup_('block', 10);
        $order = SalesOrder::create(['company_id' => $company->id, 'client_id' => $client->id, 'order_number' => 'SO-1', 'order_date' => now(), 'status' => 'confirmed', 'currency' => 'SAR']);
        $soLine = SalesOrderItem::create(['sales_order_id' => $order->id, 'item_id' => $item->id, 'description' => 'Pump', 'quantity' => 8, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => 120, 'line_total' => 800, 'sort_order' => 0]);

        $svc = app(StockAvailability::class);
        $this->assertEquals(8.0, $svc->reserved($item->id));

        // Someone else wants 5 of the 10 — but 8 are promised, so only 2 are free.
        $inv = $this->draftInvoice($company, $client, $w, $item, 5);
        $this->actingAs($owner)->post(route('app.invoices.send', $inv))->assertSessionHas('error');

        // The order's own invoice for 8 is fine: it consumes its own reservation.
        $own = $this->draftInvoice($company, $client, $w, $item, 8, $order->id, $soLine->id);
        $this->actingAs($owner)->post(route('app.invoices.send', $own));
        $this->assertSame('sent', $own->fresh()->status);
    }
}
