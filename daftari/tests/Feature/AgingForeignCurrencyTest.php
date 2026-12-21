<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgingForeignCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function company(): array
    {
        $c = Company::create(['name' => 'Acme', 'slug' => 'x-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'is_active' => true, 'sort_order' => 2]);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);

        return [$c, $u];
    }

    private function invoice(Company $c, Client $client, string $number, float $total, string $currency = 'SAR', float $rate = 1.0, float $paid = 0): Invoice
    {
        return Invoice::create([
            'company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => $number, 'status' => 'sent',
            'issue_date' => now()->subDays(40)->toDateString(), 'due_date' => now()->subDays(10)->toDateString(),
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'amount_paid' => $paid,
            'currency' => $currency, 'exchange_rate' => $rate,
        ]);
    }

    private function bill(Company $c, Supplier $s, string $number, float $total, string $currency = 'SAR', float $rate = 1.0): Bill
    {
        return Bill::create([
            'company_id' => $c->id, 'supplier_id' => $s->id, 'bill_number' => $number, 'status' => 'posted',
            'bill_date' => now()->subDays(5)->toDateString(), 'due_date' => now()->addDays(10)->toDateString(),
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'amount_paid' => 0,
            'currency' => $currency, 'exchange_rate' => $rate,
        ]);
    }

    public function test_receivables_aging_includes_foreign_invoices_at_their_booking_rate(): void
    {
        [$c, $u] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'Customer A']);
        $this->invoice($c, $client, 'INV-1', 115, 'SAR', 1.0, 50);   // 65 open
        $this->invoice($c, $client, 'INV-2', 230);                    // 230 open
        $this->invoice($c, $client, 'INV-3', 115, 'USD', 3.75);       // 431.25 open in SAR

        $r = $this->actingAs($u)->get(route('app.reports.aging', ['type' => 'receivables']));
        $r->assertOk();
        $this->assertSame(726.25, round($r->viewData('totals')['total'], 2));
        $this->assertSame(1, $r->viewData('foreignCount'));
        $r->assertSee('Includes 1 foreign-currency documents converted to SAR at their booking rate.');
    }

    public function test_payables_aging_includes_foreign_bills(): void
    {
        [$c, $u] = $this->company();
        $s = Supplier::create(['company_id' => $c->id, 'name' => 'Supplier A']);
        $this->bill($c, $s, 'B-1', 100);
        $this->bill($c, $s, 'B-2', 40, 'USD', 3.75); // 150 SAR

        $r = $this->actingAs($u)->get(route('app.reports.aging', ['type' => 'payables']));
        $this->assertSame(250.0, round($r->viewData('totals')['total'], 2));
        $this->assertSame(1, $r->viewData('foreignCount'));
    }

    public function test_detail_rows_show_base_value_and_original_currency(): void
    {
        [$c, $u] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'Customer A']);
        $this->invoice($c, $client, 'INV-U', 100, 'USD', 3.75);
        $this->invoice($c, $client, 'INV-S', 50);

        $r = $this->actingAs($u)->get(route('app.reports.aging-details', ['type' => 'receivables']));
        $r->assertOk();
        $this->assertSame(425.0, round($r->viewData('totalDue'), 2));
        $usd = $r->viewData('rows')->firstWhere('reference', 'INV-U');
        $this->assertSame(375.0, $usd['due']);
        $this->assertSame('USD', $usd['currency']);
        $this->assertSame(100.0, $usd['originalDue']);
        $this->assertTrue($usd['foreign']);
        $this->assertFalse($r->viewData('rows')->firstWhere('reference', 'INV-S')['foreign']);

        $csv = $this->actingAs($u)->get(route('app.reports.aging-details', ['type' => 'receivables', 'export' => 'csv']))->streamedContent();
        $this->assertStringContainsString('INV-U', $csv);
        $this->assertStringContainsString('375.00', $csv);
        $this->assertStringContainsString('USD', $csv);
    }

    public function test_excel_and_pdf_exports_still_render_with_foreign_documents(): void
    {
        [$c, $u] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'Customer A']);
        $this->invoice($c, $client, 'INV-U', 100, 'USD', 3.75);

        foreach (['aging', 'aging-details'] as $route) {
            foreach (['excel', 'pdf', 'csv'] as $export) {
                $this->actingAs($u)->get(route('app.reports.'.$route, ['type' => 'receivables', 'export' => $export]))->assertOk();
            }
        }
    }

    public function test_other_companies_documents_never_appear(): void
    {
        [$c, $u] = $this->company();
        $other = Company::create(['name' => 'Other', 'slug' => 'x-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $theirs = Client::create(['company_id' => $other->id, 'name' => 'Theirs']);
        $this->invoice($other, $theirs, 'INV-X', 999, 'USD', 3.75);

        $r = $this->actingAs($u)->get(route('app.reports.aging', ['type' => 'receivables']));
        $this->assertSame(0.0, round($r->viewData('totals')['total'], 2));
        $this->assertSame(0, $r->viewData('foreignCount'));
    }
}
