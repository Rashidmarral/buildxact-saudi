<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Salesperson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(Company $c, Client $cl, ?Salesperson $sp, array $x = []): Invoice
    {
        static $n = 0;

        return Invoice::create($x + [
            'company_id' => $c->id, 'client_id' => $cl->id, 'salesperson_id' => $sp?->id, 'invoice_number' => 'INV-A'.(++$n), 'type' => 'standard',
            'status' => 'sent', 'issue_date' => now()->toDateString(), 'subtotal' => 1000, 'discount_total' => 100, 'vat_total' => 135, 'total' => 1035,
            'currency' => 'SAR', 'exchange_rate' => 1,
        ]);
    }

    private function setUpAll(): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $big = Client::create(['company_id' => $c->id, 'name' => 'Big Buyer']);
        $small = Client::create(['company_id' => $c->id, 'name' => 'Small Buyer']);
        $sp = Salesperson::create(['company_id' => $c->id, 'name' => 'Omar', 'commission_rate' => 5, 'is_active' => true]);

        return [$c, $owner, $big, $small, $sp];
    }

    public function test_customers_are_ranked_net_of_discount_and_credit_notes_and_excluded_statuses_are_ignored(): void
    {
        [$c, $owner, $big, $small, $sp] = $this->setUpAll();
        $a = $this->invoice($c, $big, $sp);                                                    // net 900
        $this->invoice($c, $big, $sp, ['subtotal' => 500, 'discount_total' => 0]);              // net 500
        $this->invoice($c, $small, null, ['subtotal' => 300, 'discount_total' => 0]);           // net 300
        $this->invoice($c, $big, $sp, ['status' => 'draft']);
        $this->invoice($c, $big, $sp, ['is_imported' => true]);
        CreditNote::create(['company_id' => $c->id, 'invoice_id' => $a->id, 'client_id' => $big->id, 'credit_note_number' => 'CN-A1', 'issue_date' => now()->toDateString(), 'status' => 'issued', 'subtotal' => 200, 'vat_total' => 30, 'total' => 230, 'currency' => 'SAR', 'exchange_rate' => 1]);

        $r = $this->actingAs($owner)->get(route('app.reports.sales-analysis', ['group' => 'customer']))->assertOk();
        $rows = $r->viewData('rows');

        $this->assertCount(2, $rows);
        $this->assertSame('Big Buyer', $rows[0]['label']);
        $this->assertSame(1200.0, $rows[0]['net']);      // 900 + 500 - 200
        $this->assertSame(200.0, $rows[0]['credits']);
        $this->assertSame(300.0, $rows[1]['net']);
        $this->assertSame(1500.0, $r->viewData('total'));
        $this->assertSame(80.0, $rows[0]['share']);
    }

    public function test_salesperson_and_month_views_and_csv_export(): void
    {
        [$c, $owner, $big, $small, $sp] = $this->setUpAll();
        $this->invoice($c, $big, $sp);
        $this->invoice($c, $small, null, ['subtotal' => 300, 'discount_total' => 0]);

        $rows = $this->actingAs($owner)->get(route('app.reports.sales-analysis', ['group' => 'salesperson']))->viewData('rows');
        $this->assertSame('Omar', $rows[0]['label']);
        $this->assertSame(900.0, $rows[0]['net']);
        $this->assertSame('(No salesperson)', $rows[1]['label']);

        $months = $this->actingAs($owner)->get(route('app.reports.sales-analysis', ['group' => 'month']))->viewData('rows');
        $this->assertCount(1, $months);
        $this->assertSame(now()->format('Y-m'), $months[0]['label']);
        $this->assertSame(1200.0, $months[0]['net']);

        $csv = $this->actingAs($owner)->get(route('app.reports.sales-analysis', ['group' => 'customer', 'export' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('Big Buyer', $csv->streamedContent());
    }

    public function test_item_and_category_views_allocate_the_invoice_discount_across_lines(): void
    {
        [$c, $owner, $big] = $this->setUpAll();
        $tyre = Item::create(['company_id' => $c->id, 'name' => 'Tyre', 'item_type' => 'product', 'unit_price' => 600, 'vat_rate' => 15, 'category' => 'Tyres']);
        $oil = Item::create(['company_id' => $c->id, 'name' => 'Oil', 'item_type' => 'product', 'unit_price' => 400, 'vat_rate' => 15, 'category' => 'Fluids']);
        $inv = $this->invoice($c, $big, null);   // subtotal 1000, discount 100 => each line keeps 90%
        InvoiceItem::create(['invoice_id' => $inv->id, 'item_id' => $tyre->id, 'description' => 'Tyre', 'quantity' => 1, 'unit_price' => 600, 'vat_rate' => 15, 'vat_amount' => 90, 'line_total' => 690]);
        InvoiceItem::create(['invoice_id' => $inv->id, 'item_id' => $oil->id, 'description' => 'Oil', 'quantity' => 2, 'unit_price' => 200, 'vat_rate' => 15, 'vat_amount' => 60, 'line_total' => 460]);

        $items = $this->actingAs($owner)->get(route('app.reports.sales-analysis', ['group' => 'item']))->viewData('rows');
        $this->assertSame('Tyre', $items[0]['label']);
        $this->assertSame(540.0, $items[0]['net']);
        $this->assertSame(360.0, $items[1]['net']);

        $cats = $this->actingAs($owner)->get(route('app.reports.sales-analysis', ['group' => 'category']))->viewData('rows');
        $this->assertSame('Tyres', $cats[0]['label']);
        $this->assertSame(900.0, round($cats->sum('net'), 2));
    }
}
