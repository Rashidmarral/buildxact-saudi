<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\PosRegister;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosShift;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InventoryTurnoverReportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Client $client;

    private Warehouse $wh;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-07-01');
        $this->company = Company::create(['name' => 'Turn Co', 'slug' => 'turn-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $this->owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
        $this->client = Client::create(['company_id' => $this->company->id, 'name' => 'Buyer']);
        $this->wh = Warehouse::create(['company_id' => $this->company->id, 'name' => 'Main']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function item(string $name, float $onHand): Item
    {
        $item = Item::forceCreate(['company_id' => $this->company->id, 'name' => $name, 'unit_price' => 20, 'purchase_price' => 10, 'track_inventory' => true, 'is_active' => true]);
        ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $this->wh->id, 'quantity' => $onHand]);

        return $item;
    }

    private function sell(Item $item, float $qty, string $date = '2027-06-01', string $status = 'sent', bool $imported = false): void
    {
        $inv = Invoice::forceCreate(['company_id' => $this->company->id, 'client_id' => $this->client->id, 'invoice_number' => 'I-'.uniqid(), 'status' => $status, 'issue_date' => $date, 'currency' => 'SAR', 'subtotal' => $qty * 20, 'vat_total' => 0, 'total' => $qty * 20, 'is_imported' => $imported]);
        InvoiceItem::forceCreate(['invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => $item->name, 'quantity' => $qty, 'unit_price' => 20, 'vat_rate' => 15, 'vat_amount' => 0, 'line_total' => $qty * 20]);
    }

    public function test_cover_and_turns_are_computed_from_units_sold_and_stock_on_hand(): void
    {
        // The 6-month window is 183 days, so 183 units sold = exactly 1 per day.
        $fast = $this->item('Fast Seller', 30);     // 30 days of cover -> healthy (not low: < 30)
        $low = $this->item('Nearly Out', 5);        // 5 days -> low
        $slow = $this->item('Overstocked', 2000);   // 2000 days -> over
        $idle = $this->item('Never Sold', 10);
        foreach ([$fast, $low, $slow] as $i) {
            $this->sell($i, 183);
        }

        $response = $this->actingAs($this->owner)->get(route('app.inventory.turnover'))->assertOk();
        $response->assertSeeInOrder(['Nearly Out', 'Fast Seller', 'Overstocked', 'Never Sold']);
        $response->assertSee('5.0')->assertSee('30.0')->assertSee('2,000.0');

        $rows = $response->viewData('rows')->keyBy(fn ($r) => $r['item']->name);
        $this->assertSame('low', $rows['Nearly Out']['status']);
        $this->assertSame('healthy', $rows['Fast Seller']['status']);
        $this->assertSame('over', $rows['Overstocked']['status']);
        $this->assertSame('none', $rows['Never Sold']['status']);
        $this->assertEqualsWithDelta(365 / 5, $rows['Nearly Out']['turns'], 0.01); // 365 units a year over 5 on hand
        $this->assertNull($rows['Never Sold']['cover']);
    }

    public function test_pos_sales_count_and_excluded_invoices_do_not(): void
    {
        $item = $this->item('Mixed', 100);
        $this->sell($item, 50, status: 'draft');
        $this->sell($item, 50, status: 'cancelled');
        $this->sell($item, 50, status: 'pending_approval');
        $this->sell($item, 50, imported: true);
        $this->sell($item, 50, date: '2025-01-01'); // outside the window

        $register = PosRegister::create(['company_id' => $this->company->id, 'name' => 'Till']);
        $shift = PosShift::create(['company_id' => $this->company->id, 'register_id' => $register->id, 'opened_by' => $this->owner->id, 'opened_at' => now()]);
        $sale = PosSale::create(['company_id' => $this->company->id, 'shift_id' => $shift->id, 'register_id' => $register->id, 'sale_number' => 'POS-1', 'status' => 'completed', 'total' => 100]);
        $sale->forceFill(['created_at' => '2027-06-10'])->save();
        PosSaleItem::create(['company_id' => $this->company->id, 'pos_sale_id' => $sale->id, 'item_id' => $item->id, 'description' => 'x', 'quantity' => 7, 'unit_price' => 20, 'vat_rate' => 15, 'vat_amount' => 0, 'line_total' => 140]);

        $rows = $this->actingAs($this->owner)->get(route('app.inventory.turnover'))->viewData('rows');
        $this->assertSame(7.0, (float) $rows->first()['sold']);
    }

    public function test_alternate_units_are_converted_to_the_base_unit(): void
    {
        $item = $this->item('Cement', 100);
        $bag = \App\Models\Unit::create(['company_id' => $this->company->id, 'name' => 'Bag']);
        $ton = \App\Models\Unit::create(['company_id' => $this->company->id, 'name' => 'Ton']);
        $item->update(['base_unit_id' => $ton->id]);
        $item->itemUnits()->create(['unit_id' => $bag->id, 'conversion_factor' => 40]);

        $inv = Invoice::forceCreate(['company_id' => $this->company->id, 'client_id' => $this->client->id, 'invoice_number' => 'I-'.uniqid(), 'status' => 'sent', 'issue_date' => '2027-06-01', 'currency' => 'SAR', 'subtotal' => 400, 'vat_total' => 0, 'total' => 400]);
        InvoiceItem::forceCreate(['invoice_id' => $inv->id, 'item_id' => $item->id, 'unit_id' => $bag->id, 'description' => 'Cement', 'quantity' => 80, 'unit_price' => 5, 'vat_rate' => 15, 'vat_amount' => 0, 'line_total' => 400]);

        $rows = $this->actingAs($this->owner)->get(route('app.inventory.turnover'))->viewData('rows');
        $this->assertEqualsWithDelta(2.0, $rows->first()['sold'], 0.0001); // 80 bags / 40 per ton
    }

    public function test_status_filter_months_and_csv(): void
    {
        $low = $this->item('Nearly Out', 5);
        $this->item('Never Sold', 10);
        $this->sell($low, 183);

        $this->actingAs($this->owner)->get(route('app.inventory.turnover', ['status' => 'low']))
            ->assertOk()->assertSee('Nearly Out')->assertDontSee('Never Sold');

        $csv = $this->actingAs($this->owner)->get(route('app.inventory.turnover', ['export' => 'csv']))->streamedContent();
        $this->assertStringContainsString('Nearly Out', $csv);
        $this->assertStringContainsString('low', $csv);

        $this->actingAs($this->owner)->get(route('app.inventory.turnover', ['months' => 5]))->assertSessionHasErrors('months');
    }

    public function test_it_only_shows_this_companys_items(): void
    {
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Item::forceCreate(['company_id' => $other->id, 'name' => 'Foreign Stock', 'unit_price' => 1, 'purchase_price' => 1, 'track_inventory' => true, 'is_active' => true]);

        $this->actingAs($this->owner)->get(route('app.inventory.turnover'))->assertOk()->assertDontSee('Foreign Stock');
    }
}
