<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GoodsReceiptTest extends TestCase
{
    use RefreshDatabase;

    private function setUpOrder(bool $enabled = true, float $qty = 10): array
    {
        $company = Company::create(['name' => 'GRN Co.', 'slug' => 'grn-'.uniqid(), 'goods_receipts_enabled' => $enabled]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Steel Supplier']);
        $order = PurchaseOrder::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'po_number' => 'PO-1', 'status' => 'approved',
            'order_date' => now()->toDateString(), 'subtotal' => $qty * 100, 'vat_total' => $qty * 15, 'total' => $qty * 115,
        ]);
        $item = PurchaseOrderItem::create([
            'purchase_order_id' => $order->id, 'description' => 'Steel bar', 'quantity' => $qty, 'unit_price' => 100,
            'vat_rate' => 15, 'vat_amount' => $qty * 15, 'line_total' => $qty * 115,
        ]);

        return [$owner, $order, $item];
    }

    private function receive(User $owner, PurchaseOrder $order, PurchaseOrderItem $item, float $qty)
    {
        return $this->actingAs($owner)->post(route('app.goods-receipts.store', $order), [
            'received_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $item->id, 'quantity' => $qty]],
        ]);
    }

    private function bill(User $owner, PurchaseOrder $order, PurchaseOrderItem $item, float $qty)
    {
        return $this->actingAs($owner)->post(route('app.purchase-orders.bill-store', $order->fresh()), [
            'bill_date' => now()->toDateString(),
            'items' => [['purchase_order_item_id' => $item->id, 'description' => 'Steel bar', 'quantity' => $qty, 'unit_price' => 100, 'vat_rate' => 15]],
        ]);
    }

    public function test_the_feature_is_off_by_default_and_hidden(): void
    {
        [$owner, $order] = $this->setUpOrder(false);

        $this->actingAs($owner)->get(route('app.goods-receipts.index'))->assertRedirect(route('app.settings.index'));
        $this->get(route('app.goods-receipts.create', $order))->assertRedirect(route('app.settings.index'));
        $this->get(route('app.purchase-orders.show', $order))->assertOk()->assertDontSee('Receive goods');
    }

    public function test_receiving_in_parts_tracks_received_quantities_and_numbers_receipts(): void
    {
        [$owner, $order, $item] = $this->setUpOrder();

        $this->actingAs($owner)->get(route('app.purchase-orders.show', $order))->assertOk()->assertSee('Receive goods');
        $this->actingAs($owner)->get(route('app.goods-receipts.create', $order))->assertOk()->assertSee('Steel bar');

        $this->receive($owner, $order, $item, 4)->assertSessionHasNoErrors();
        $this->receive($owner, $order, $item, 3)->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(7.0, $item->fresh()->receivedQuantity(), 0.001);
        $this->assertEqualsWithDelta(3.0, $item->fresh()->receivableQuantity(), 0.001);
        $this->assertSame(['GRN-00001', 'GRN-00002'], GoodsReceipt::orderBy('id')->pluck('receipt_number')->all());

        $this->actingAs($owner)->get(route('app.goods-receipts.index'))->assertOk()->assertSee('GRN-00002');
        $this->actingAs($owner)->get(route('app.goods-receipts.show', GoodsReceipt::first()))->assertOk()->assertSee('Steel bar');
        $this->actingAs($owner)->get(route('app.purchase-orders.show', $order))->assertSee('Receiving progress');
    }

    public function test_you_cannot_receive_more_than_is_outstanding(): void
    {
        [$owner, $order, $item] = $this->setUpOrder(true, 10);
        $this->receive($owner, $order, $item, 8)->assertSessionHasNoErrors();

        $this->receive($owner, $order, $item, 5)->assertSessionHasErrors('items');
        $this->assertEqualsWithDelta(8.0, $item->fresh()->receivedQuantity(), 0.001);
        $this->receive($owner, $order, $item, 0)->assertSessionHasErrors('items');
    }

    public function test_a_bill_can_only_cover_goods_that_were_received(): void
    {
        [$owner, $order, $item] = $this->setUpOrder();

        $this->bill($owner, $order, $item, 5)->assertSessionHasErrors('items');
        $this->assertSame(0, $order->bills()->count());

        $this->receive($owner, $order, $item, 6);
        $this->bill($owner, $order, $item, 7)->assertSessionHasErrors('items');
        $this->bill($owner, $order, $item, 6)->assertSessionDoesntHaveErrors();
        $this->assertSame(1, $order->bills()->count());

        // Nothing left that is received but unbilled.
        $this->bill($owner, $order, $item, 1)->assertSessionHasErrors('items');

        $this->receive($owner, $order, $item, 4);
        $this->bill($owner, $order, $item, 4)->assertSessionDoesntHaveErrors();
        $this->assertSame('converted', $order->fresh()->status);
    }

    public function test_billing_is_not_restricted_when_the_feature_is_off(): void
    {
        [$owner, $order, $item] = $this->setUpOrder(false);

        $this->bill($owner, $order, $item, 5)->assertSessionDoesntHaveErrors();
        $this->assertSame(1, $order->bills()->count());
    }

    public function test_voiding_a_receipt_frees_the_quantity_unless_it_was_already_billed(): void
    {
        [$owner, $order, $item] = $this->setUpOrder();
        $this->receive($owner, $order, $item, 6);
        $this->receive($owner, $order, $item, 2);
        [$first, $second] = [GoodsReceipt::orderBy('id')->first(), GoodsReceipt::orderByDesc('id')->first()];

        $this->bill($owner, $order, $item, 7);

        // 8 received, 7 billed: voiding the 2 leaves 6 < 7 billed, so it is refused.
        $this->actingAs($owner)->post(route('app.goods-receipts.void', $second))->assertSessionHasErrors('receipt');
        $this->assertFalse($second->fresh()->isVoid());

        $this->receive($owner, $order->fresh(), $item, 2);
        $third = GoodsReceipt::orderByDesc('id')->first();
        $this->actingAs($owner)->post(route('app.goods-receipts.void', $third))->assertSessionHasNoErrors();
        $this->assertTrue($third->fresh()->isVoid());
        $this->assertEqualsWithDelta(8.0, $item->fresh()->receivedQuantity(), 0.001);
    }

    public function test_the_setting_is_saved_from_settings(): void
    {
        [$owner] = $this->setUpOrder(false);
        $this->actingAs($owner)->get(route('app.settings.index'))->assertOk()->assertSee('goods_receipts_enabled', false);

        $this->put(route('app.settings.update'), ['name' => 'GRN Co.', 'invoice_prefix' => 'INV', 'primary_customer_type' => 'b2b', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up', 'goods_receipts_enabled' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($owner->company->fresh()->goods_receipts_enabled);
    }
}
