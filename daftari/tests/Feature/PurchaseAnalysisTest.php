<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private function bill(Company $c, Supplier $s, array $x = []): Bill
    {
        static $n = 0;

        return Bill::create($x + [
            'company_id' => $c->id, 'supplier_id' => $s->id, 'bill_number' => 'B-'.(++$n), 'status' => 'posted',
            'bill_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => 1000, 'discount_total' => 100, 'vat_total' => 135, 'total' => 1035, 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);
    }

    private function base(): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);

        return [$c, $owner, Supplier::create(['company_id' => $c->id, 'name' => 'Big Supplier']), Supplier::create(['company_id' => $c->id, 'name' => 'Small Supplier'])];
    }

    public function test_suppliers_are_ranked_net_of_discount_and_returns_and_excluded_bills_are_ignored(): void
    {
        [$c, $owner, $big, $small] = $this->base();
        $first = $this->bill($c, $big);                                                // net 900
        $this->bill($c, $big, ['subtotal' => 500, 'discount_total' => 0]);             // net 500
        $this->bill($c, $small, ['subtotal' => 300, 'discount_total' => 0]);           // net 300
        $this->bill($c, $big, ['status' => 'draft']);
        $this->bill($c, $big, ['status' => 'void']);
        PurchaseReturn::create(['company_id' => $c->id, 'bill_id' => $first->id, 'supplier_id' => $big->id, 'return_number' => 'PR-1', 'issue_date' => now()->toDateString(), 'status' => 'issued', 'subtotal' => 200, 'vat_total' => 30, 'total' => 230, 'currency' => 'SAR', 'exchange_rate' => 1]);

        $r = $this->actingAs($owner)->get(route('app.reports.purchase-analysis', ['group' => 'supplier']))->assertOk();
        $rows = $r->viewData('rows');

        $this->assertCount(2, $rows);
        $this->assertSame('Big Supplier', $rows[0]['label']);
        $this->assertSame(1200.0, $rows[0]['net']);        // 900 + 500 - 200
        $this->assertSame(200.0, $rows[0]['returns']);
        $this->assertSame(300.0, $rows[1]['net']);
        $this->assertSame(1500.0, $r->viewData('total'));
        $this->assertSame(80.0, $rows[0]['share']);
    }

    public function test_item_view_spreads_the_bill_discount_and_month_view_and_csv_work(): void
    {
        [$c, $owner, $big] = $this->base();
        $tyre = Item::create(['company_id' => $c->id, 'name' => 'Tyre', 'item_type' => 'product', 'unit_price' => 600, 'vat_rate' => 15, 'category' => 'Tyres']);
        $oil = Item::create(['company_id' => $c->id, 'name' => 'Oil', 'item_type' => 'product', 'unit_price' => 400, 'vat_rate' => 15, 'category' => 'Fluids']);
        $bill = $this->bill($c, $big);                                                 // 1000 less 100 => lines keep 90%
        BillItem::create(['bill_id' => $bill->id, 'item_id' => $tyre->id, 'description' => 'Tyre', 'quantity' => 1, 'unit_price' => 600, 'vat_rate' => 15, 'vat_amount' => 90, 'line_total' => 600]);
        BillItem::create(['bill_id' => $bill->id, 'item_id' => $oil->id, 'description' => 'Oil', 'quantity' => 1, 'unit_price' => 400, 'vat_rate' => 15, 'vat_amount' => 60, 'line_total' => 400]);

        $items = $this->actingAs($owner)->get(route('app.reports.purchase-analysis', ['group' => 'item']))->viewData('rows');
        $this->assertSame('Tyre', $items[0]['label']);
        $this->assertSame(540.0, $items[0]['net']);
        $this->assertSame(360.0, $items[1]['net']);

        $cats = $this->actingAs($owner)->get(route('app.reports.purchase-analysis', ['group' => 'category']))->viewData('rows');
        $this->assertSame(['Tyres', 'Fluids'], $cats->pluck('label')->all());

        $months = $this->actingAs($owner)->get(route('app.reports.purchase-analysis', ['group' => 'month']))->viewData('rows');
        $this->assertSame(now()->format('Y-m'), $months[0]['label']);
        $this->assertSame(900.0, $months[0]['net']);

        $csv = $this->actingAs($owner)->get(route('app.reports.purchase-analysis', ['group' => 'supplier', 'export' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('Big Supplier', $csv->streamedContent());
    }

    public function test_another_companys_bills_never_show(): void
    {
        [$c, $owner, $big] = $this->base();
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $theirs = Supplier::create(['company_id' => $other->id, 'name' => 'Foreign Supplier']);
        $this->bill($other, $theirs);
        $this->bill($c, $big);

        $rows = $this->actingAs($owner)->get(route('app.reports.purchase-analysis'))->viewData('rows');

        $this->assertSame(['Big Supplier'], $rows->pluck('label')->all());
    }
}
