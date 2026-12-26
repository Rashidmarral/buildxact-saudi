<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Found while auditing the app against an external accounts review:
 * PurchaseOrderController::void() was the one action in that controller
 * with no audit log at all (its approve/reject/bill actions all record
 * one) — and when blocked by an already-billed order, it silently did
 * nothing while still reporting "Purchase order voided." either way.
 */
class PurchaseOrderVoidAuditTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrder(string $status = 'approved'): array
    {
        $company = Company::create(['name' => 'Void Audit Co.', 'slug' => 'void-audit-'.uniqid()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Steel Supplier']);

        $order = PurchaseOrder::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id,
            'po_number' => 'PO-1', 'status' => $status, 'order_date' => now()->toDateString(),
            'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150,
        ]);

        return [$owner, $order];
    }

    public function test_voiding_a_voidable_order_writes_an_audit_log_entry(): void
    {
        [$owner, $order] = $this->makeOrder();

        $this->actingAs($owner)->post(route('app.purchase-orders.void', $order))
            ->assertSessionDoesntHaveErrors();

        $this->assertSame('void', $order->fresh()->status);
        $log = AuditLog::where('action', 'purchase_order.void')->where('subject_id', $order->id)->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('PO-1', $log->description);
    }

    public function test_voiding_a_converted_order_is_rejected_with_an_error_and_logs_nothing(): void
    {
        [$owner, $order] = $this->makeOrder('converted');

        $this->actingAs($owner)->post(route('app.purchase-orders.void', $order))
            ->assertSessionHasErrors('purchase_order');

        $this->assertSame('converted', $order->fresh()->status);
        $this->assertNull(AuditLog::where('action', 'purchase_order.void')->first());
    }

    public function test_voiding_a_partially_billed_order_is_rejected_with_an_error(): void
    {
        [$owner, $order] = $this->makeOrder('partially_billed');

        $this->actingAs($owner)->post(route('app.purchase-orders.void', $order))
            ->assertSessionHasErrors('purchase_order');

        $this->assertSame('partially_billed', $order->fresh()->status);
    }
}
