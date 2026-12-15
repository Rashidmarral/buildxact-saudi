<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierDeliveryPerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(Company $c, Supplier $s, string $no, string $expected, array $receipts): PurchaseOrder
    {
        $po = PurchaseOrder::forceCreate(['company_id' => $c->id, 'supplier_id' => $s->id, 'po_number' => $no, 'status' => 'approved',
            'order_date' => '2027-02-01', 'expected_date' => $expected, 'subtotal' => 100, 'vat_total' => 15, 'total' => 115]);
        $line = PurchaseOrderItem::forceCreate(['purchase_order_id' => $po->id, 'description' => 'Goods', 'quantity' => 10, 'unit_price' => 10, 'vat_rate' => 15]);
        foreach ($receipts as $i => [$date, $qty, $status]) {
            $gr = GoodsReceipt::forceCreate(['company_id' => $c->id, 'purchase_order_id' => $po->id, 'supplier_id' => $s->id, 'receipt_number' => $no.'-R'.$i,
                'received_date' => $date, 'status' => $status]);
            GoodsReceiptItem::forceCreate(['goods_receipt_id' => $gr->id, 'purchase_order_item_id' => $line->id, 'quantity' => $qty]);
        }

        return $po;
    }

    public function test_report_scores_on_time_in_full_and_ignores_void_receipts_and_undelivered_orders(): void
    {
        Carbon::setTestNow('2027-03-20');
        $company = Company::create(['name' => 'D Co', 'slug' => 'd-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $good = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S1', 'name' => 'Punctual Ltd']);
        $bad = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S2', 'name' => 'Slow Ltd']);

        // Punctual: on time and in full, twice (second in two parts, first part on time).
        $this->order($company, $good, 'PO-A', '2027-02-20', [['2027-02-18', 10, 'posted']]);
        $this->order($company, $good, 'PO-B', '2027-02-25', [['2027-02-25', 4, 'posted'], ['2027-03-01', 6, 'posted']]);
        // Slow: 5 days late and short (6 of 10), plus an order with only a void receipt and one undelivered order (both ignored).
        $this->order($company, $bad, 'PO-C', '2027-02-20', [['2027-02-25', 6, 'posted']]);
        $this->order($company, $bad, 'PO-D', '2027-02-20', [['2027-02-19', 10, 'void']]);
        $this->order($company, $bad, 'PO-E', '2027-02-20', []);

        $res = $this->actingAs($owner)->get(route('app.reports.supplier-delivery-performance'))->assertOk();
        $rows = $res->viewData('rows')->keyBy(fn ($r) => $r['supplier']->name);

        $this->assertSame([2, 100, 100, null], [$rows['Punctual Ltd']['orders'], $rows['Punctual Ltd']['on_time_pct'], $rows['Punctual Ltd']['in_full_pct'], $rows['Punctual Ltd']['avg_days_late']]);
        $this->assertSame([1, 0, 0, 5.0], [$rows['Slow Ltd']['orders'], $rows['Slow Ltd']['on_time_pct'], $rows['Slow Ltd']['in_full_pct'], $rows['Slow Ltd']['avg_days_late']]);
        $this->assertSame(3, $res->viewData('orderTotal'));
        $this->assertSame(67, $res->viewData('overallOnTime'));
        // Worst on-time first.
        $this->assertSame('Slow Ltd', $res->viewData('rows')->first()['supplier']->name);
    }
}
