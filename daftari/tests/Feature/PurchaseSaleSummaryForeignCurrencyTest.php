<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseSaleSummaryForeignCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function owner(string $currency = 'SAR'): array
    {
        $c = Company::create(['name' => 'Acme', 'slug' => 'x-'.uniqid(), 'status' => 'active', 'currency' => $currency]);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);

        return [$c, $u];
    }

    private function invoice(Company $c, Client $client, string $n, float $total, string $cur = 'SAR', float $rate = 1.0): Invoice
    {
        return Invoice::create([
            'company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => $n, 'status' => 'sent',
            'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'currency' => $cur, 'exchange_rate' => $rate,
        ]);
    }

    private function bill(Company $c, Supplier $s, string $n, float $total, string $cur = 'SAR', float $rate = 1.0): Bill
    {
        return Bill::create([
            'company_id' => $c->id, 'supplier_id' => $s->id, 'bill_number' => $n, 'status' => 'posted',
            'bill_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'currency' => $cur, 'exchange_rate' => $rate,
        ]);
    }

    public function test_monthly_figures_include_foreign_documents_at_their_booking_rate(): void
    {
        [$c, $u] = $this->owner();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $supplier = Supplier::create(['company_id' => $c->id, 'name' => 'S']);
        $this->invoice($c, $client, 'I-1', 1000);
        $this->invoice($c, $client, 'I-2', 500, 'USD', 3.75);   // 1875 SAR
        $this->bill($c, $supplier, 'B-1', 400);
        $this->bill($c, $supplier, 'B-2', 100, 'EUR', 4.0);     // 400 SAR

        $r = $this->actingAs($u)->get(route('app.reports.purchase-sale-summary'));

        $r->assertOk();
        $this->assertSame(2875.0, $r->viewData('salesTotal'));
        $this->assertSame(800.0, $r->viewData('purchasesTotal'));
        $this->assertSame(2075.0, $r->viewData('net'));
        $this->assertSame(2, $r->viewData('foreignCount'));
        $month = $r->viewData('rows')->first(fn ($row) => $row['month']->isSameMonth(now()) && $row['month']->isSameYear(now()));
        $this->assertSame(2875.0, (float) $month['sales']);
        $this->assertSame(800.0, (float) $month['purchases']);
        $r->assertSee('Includes 2 foreign-currency documents converted to SAR at their booking rate.');
    }

    public function test_no_note_when_everything_is_in_the_base_currency(): void
    {
        [$c, $u] = $this->owner();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $this->invoice($c, $client, 'I-1', 1000);

        $r = $this->actingAs($u)->get(route('app.reports.purchase-sale-summary'));

        $this->assertSame(1000.0, $r->viewData('salesTotal'));
        $this->assertSame(0, $r->viewData('foreignCount'));
        $r->assertDontSee('foreign-currency documents');
    }

    public function test_exports_render_and_other_companies_are_excluded(): void
    {
        [$c, $u] = $this->owner();
        [$other] = $this->owner();
        $theirs = Client::create(['company_id' => $other->id, 'name' => 'Theirs']);
        $this->invoice($other, $theirs, 'I-X', 999, 'USD', 3.75);
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $this->invoice($c, $client, 'I-1', 100, 'USD', 3.75);

        foreach (['csv', 'excel', 'pdf'] as $export) {
            $this->actingAs($u)->get(route('app.reports.purchase-sale-summary', ['export' => $export]))->assertOk();
        }
        $this->assertSame(375.0, $this->actingAs($u)->get(route('app.reports.purchase-sale-summary'))->viewData('salesTotal'));
    }
}
