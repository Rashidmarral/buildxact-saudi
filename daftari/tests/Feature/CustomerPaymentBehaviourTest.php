<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerPaymentBehaviourTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(Company $c, Client $cl, string $n, int $issuedDaysAgo, int $dueDaysAgo, ?int $paidDaysAgo, array $x = []): Invoice
    {
        $i = Invoice::create($x + ['company_id' => $c->id, 'client_id' => $cl->id, 'invoice_number' => $n, 'type' => 'standard', 'status' => 'sent',
            'issue_date' => now()->subDays($issuedDaysAgo)->toDateString(), 'due_date' => now()->subDays($dueDaysAgo)->toDateString(),
            'subtotal' => 100, 'total' => 115, 'vat_total' => 15, 'currency' => 'SAR', 'exchange_rate' => 1]);
        if ($paidDaysAgo !== null) {
            InvoicePayment::create(['invoice_id' => $i->id, 'amount' => 115, 'paid_at' => now()->subDays($paidDaysAgo)->toDateString(), 'method' => 'cash']);
            $i->update(['amount_paid' => 115, 'status' => 'paid']);
        }

        return $i;
    }

    public function test_averages_late_share_and_overdue(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $slow = Client::create(['company_id' => $company->id, 'name' => 'Slow Payer']);
        $fast = Client::create(['company_id' => $company->id, 'name' => 'Fast Payer']);

        // Slow: issued 100d ago, due 70d ago, paid 40d ago → 60 days to pay, 30 days late.
        $this->invoice($company, $slow, 'S1', 100, 70, 40);
        // Slow: issued 50d ago, due 20d ago, still open → overdue 115.
        $this->invoice($company, $slow, 'S2', 50, 20, null);
        // Fast: issued 30d ago, due in 0d, paid 20d ago → 10 days, on time.
        $this->invoice($company, $fast, 'F1', 30, 0, 20);
        // Ignored: draft, cancelled, imported.
        $this->invoice($company, $fast, 'X1', 30, 0, null, ['status' => 'draft']);
        $this->invoice($company, $fast, 'X2', 30, 0, null, ['status' => 'cancelled']);
        $this->invoice($company, $fast, 'X3', 30, 0, 10, ['is_imported' => true]);

        $r = $this->actingAs($owner)->get(route('app.reports.customer-payment-behaviour'))->assertOk();
        $rows = $r->viewData('rows')->keyBy(fn ($x) => $x['client']->name);

        $this->assertSame(60.0, $rows['Slow Payer']['avg_days']);
        $this->assertSame(100, $rows['Slow Payer']['late_pct']);
        $this->assertSame(30.0, $rows['Slow Payer']['avg_late_days']);
        $this->assertSame(115.0, $rows['Slow Payer']['overdue']);
        $this->assertSame(10.0, $rows['Fast Payer']['avg_days']);
        $this->assertSame(0, $rows['Fast Payer']['late_pct']);
        $this->assertSame(1, $rows['Fast Payer']['invoices'], 'draft, cancelled and imported are excluded');
        $this->assertSame('Slow Payer', $r->viewData('rows')->first()['client']->name, 'slowest payer first');
        $this->assertSame(35.0, $r->viewData('overallAvg'));
        $r->assertSee('Customer payment behaviour');
    }

    public function test_window_filter_and_isolation(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $cl = Client::create(['company_id' => $company->id, 'name' => 'Old Client']);
        $this->invoice($company, $cl, 'O1', 400, 370, 350);

        $this->actingAs($owner);
        $this->assertCount(0, $this->get(route('app.reports.customer-payment-behaviour', ['months' => 12]))->viewData('rows'));
        $this->assertCount(1, $this->get(route('app.reports.customer-payment-behaviour', ['months' => 24]))->viewData('rows'));

        $other = Company::create(['name' => 'Other', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $o = User::factory()->create(['role' => 'owner', 'company_id' => $other->id, 'status' => 'active']);
        $this->assertCount(0, $this->actingAs($o)->get(route('app.reports.customer-payment-behaviour', ['months' => 24]))->viewData('rows'));
    }
}
