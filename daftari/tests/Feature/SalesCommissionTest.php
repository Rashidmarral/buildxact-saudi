<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Salesperson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesCommissionTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Buyer']);
        $sp = Salesperson::create(['company_id' => $company->id, 'name' => 'Omar', 'commission_rate' => 5, 'is_active' => true]);

        return [$company, $owner, $client, $sp];
    }

    private function invoice(Company $c, Client $cl, ?Salesperson $sp, array $x = []): Invoice
    {
        static $n = 0;

        return Invoice::create($x + [
            'company_id' => $c->id, 'client_id' => $cl->id, 'salesperson_id' => $sp?->id, 'invoice_number' => 'INV-C'.(++$n), 'type' => 'standard',
            'status' => 'sent', 'issue_date' => now()->toDateString(), 'subtotal' => 1000, 'discount_total' => 100, 'vat_total' => 135, 'total' => 1035,
            'currency' => 'SAR', 'exchange_rate' => 1,
        ]);
    }

    public function test_invoiced_basis_uses_net_sales_less_credit_notes(): void
    {
        [$c, $owner, $cl, $sp] = $this->setUpAll();
        $a = $this->invoice($c, $cl, $sp);                       // net 900
        $this->invoice($c, $cl, $sp, ['subtotal' => 500, 'discount_total' => 0, 'total' => 575, 'vat_total' => 75]); // net 500
        $this->invoice($c, $cl, $sp, ['status' => 'draft']);      // ignored
        $this->invoice($c, $cl, $sp, ['status' => 'cancelled']);  // ignored
        $this->invoice($c, $cl, $sp, ['is_imported' => true]);    // ignored
        $this->invoice($c, $cl, null);                            // no salesperson
        CreditNote::create(['company_id' => $c->id, 'invoice_id' => $a->id, 'client_id' => $cl->id, 'credit_note_number' => 'CN-1', 'issue_date' => now()->toDateString(), 'status' => 'issued', 'subtotal' => 200, 'vat_total' => 30, 'total' => 230, 'currency' => 'SAR', 'exchange_rate' => 1]);

        $r = $this->actingAs($owner)->get(route('app.salespersons.commission'))->assertOk();
        $rows = $r->viewData('rows');
        $this->assertCount(1, $rows);
        $this->assertSame(1200.0, $rows[0]['base']);        // 900 + 500 - 200
        $this->assertSame(60.0, $rows[0]['commission']);    // 5%
        $r->assertSee('Omar');
    }

    public function test_collected_basis_uses_the_net_share_of_each_payment(): void
    {
        [$c, $owner, $cl, $sp] = $this->setUpAll();
        $a = $this->invoice($c, $cl, $sp); // net 900, total 1035
        InvoicePayment::create(['invoice_id' => $a->id, 'amount' => 517.5, 'paid_at' => now()->toDateString(), 'method' => 'cash']); // half of it
        InvoicePayment::create(['invoice_id' => $a->id, 'amount' => 100, 'paid_at' => now()->subYear()->toDateString(), 'method' => 'cash']); // outside the period

        $rows = $this->actingAs($owner)->get(route('app.salespersons.commission', ['basis' => 'collected']))->assertOk()->viewData('rows');
        $this->assertSame(450.0, $rows[0]['base']);
        $this->assertSame(22.5, $rows[0]['commission']);
    }

    public function test_period_and_salesperson_filters_and_company_isolation(): void
    {
        [$c, $owner, $cl, $sp] = $this->setUpAll();
        $other = Salesperson::create(['company_id' => $c->id, 'name' => 'Lina', 'commission_rate' => 2, 'is_active' => true]);
        $this->invoice($c, $cl, $sp, ['issue_date' => now()->subMonths(3)->toDateString()]);
        $this->invoice($c, $cl, $other);

        $this->actingAs($owner);
        $this->assertCount(1, $this->get(route('app.salespersons.commission'))->viewData('rows'));
        $this->assertCount(2, $this->get(route('app.salespersons.commission', ['from' => now()->subMonths(6)->toDateString()]))->viewData('rows'));
        $this->assertCount(1, $this->get(route('app.salespersons.commission', ['from' => now()->subMonths(6)->toDateString(), 'salesperson_id' => $sp->id]))->viewData('rows'));

        [$c2, $owner2, $cl2, $sp2] = $this->setUpAll();
        $this->invoice($c2, $cl2, $sp2);
        $this->assertCount(1, $this->actingAs($owner2)->get(route('app.salespersons.commission'))->viewData('rows'));
    }
}
