<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesReportForeignCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): array
    {
        $c = Company::create(['name' => 'Acme', 'slug' => 'x-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);

        return [$c, $u];
    }

    private function invoice(Company $c, Client $client, string $n, float $price, float $vatRate, string $cur = 'SAR', float $rate = 1.0, float $discount = 0): Invoice
    {
        $vat = round($price * $vatRate / 100, 2);
        $i = Invoice::create([
            'company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => $n, 'status' => 'sent',
            'issue_date' => now()->toDateString(), 'currency' => $cur, 'exchange_rate' => $rate,
            'subtotal' => $price, 'discount_total' => $discount, 'vat_total' => $vat, 'total' => $price + $vat - $discount,
        ]);
        $i->items()->create(['description' => 'Line', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => $vatRate, 'vat_amount' => $vat, 'line_total' => $price + $vat]);

        return $i;
    }

    public function test_foreign_invoices_count_at_their_booking_rate(): void
    {
        [$c, $u] = $this->owner();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $this->invoice($c, $client, 'I-SAR', 1000, 15);                  // 1000 + 150
        $this->invoice($c, $client, 'I-USD', 100, 15, 'USD', 3.75);      // 375 + 56.25

        $r = $this->actingAs($u)->get(route('app.reports.sales'));

        $r->assertOk();
        $this->assertSame(2, $r->viewData('invoiceCount'));
        $this->assertSame(1375.0, $r->viewData('taxableSales'));
        $this->assertSame(206.25, $r->viewData('taxTotal'));
        $this->assertSame(1581.25, $r->viewData('totalSales'));
        $this->assertSame(1, $r->viewData('foreignCount'));
        $r->assertSee('Includes 1 foreign-currency documents converted to SAR at their booking rate.');
    }

    public function test_overall_discount_is_converted_too(): void
    {
        [$c, $u] = $this->owner();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $this->invoice($c, $client, 'I-USD', 100, 0, 'USD', 4.0, 10);   // 10 USD discount = 40 SAR

        $r = $this->actingAs($u)->get(route('app.reports.sales'));

        $this->assertSame(40.0, $r->viewData('discountTotal'));
        $this->assertSame(360.0, $r->viewData('totalSales'));           // (100 - 10) USD x 4
    }

    public function test_min_and_max_filters_apply_to_the_converted_amount(): void
    {
        [$c, $u] = $this->owner();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $this->invoice($c, $client, 'I-USD', 100, 0, 'USD', 3.75);      // 375 SAR

        $this->assertSame(1, $this->actingAs($u)->get(route('app.reports.sales', ['min_amount' => 300]))->viewData('invoiceCount'));
        $this->assertSame(0, $this->actingAs($u)->get(route('app.reports.sales', ['min_amount' => 400]))->viewData('invoiceCount'));
    }

    public function test_exports_render_and_other_companies_are_excluded(): void
    {
        [$c, $u] = $this->owner();
        [$other] = $this->owner();
        $theirs = Client::create(['company_id' => $other->id, 'name' => 'Theirs']);
        $this->invoice($other, $theirs, 'I-X', 999, 15, 'USD', 3.75);
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $this->invoice($c, $client, 'I-1', 100, 0, 'USD', 3.75);

        foreach (['csv', 'excel', 'pdf'] as $export) {
            $this->actingAs($u)->get(route('app.reports.sales', ['export' => $export]))->assertOk();
        }
        $this->assertSame(375.0, $this->actingAs($u)->get(route('app.reports.sales'))->viewData('totalSales'));
    }
}
