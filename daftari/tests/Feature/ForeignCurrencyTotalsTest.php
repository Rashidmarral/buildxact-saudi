<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Totals that used to add raw amounts across currencies (a 100 USD
 * invoice counted as 100 SAR): the customer portal dashboard, project
 * revenue/costs and the project profitability report.
 */
class ForeignCurrencyTotalsTest extends TestCase
{
    use RefreshDatabase;

    private function company(): array
    {
        $c = Company::create(['name' => 'Acme', 'slug' => 'x-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);

        return [$c, $u];
    }

    private function invoice(Company $c, Client $client, string $n, float $total, string $cur = 'SAR', float $rate = 1.0, ?int $projectId = null, float $paid = 0): Invoice
    {
        return Invoice::create([
            'company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => $n, 'status' => 'sent',
            'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'amount_paid' => $paid,
            'currency' => $cur, 'exchange_rate' => $rate, 'project_id' => $projectId,
        ]);
    }

    public function test_invoice_and_bill_convert_to_base_by_booking_rate(): void
    {
        [$c] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $usd = $this->invoice($c, $client, 'I-1', 100, 'USD', 3.75, null, 40);
        $sar = $this->invoice($c, $client, 'I-2', 100);

        $this->assertSame(3.75, $usd->rateToBase('SAR'));
        $this->assertSame(375.0, $usd->totalInBase('SAR'));
        $this->assertSame(225.0, $usd->balanceDueInBase('SAR'));   // 60 USD open
        $this->assertSame(1.0, $sar->rateToBase('SAR'));
        $this->assertSame(100.0, $sar->totalInBase());
    }

    public function test_project_revenue_and_costs_are_in_one_currency(): void
    {
        [$c] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $supplier = Supplier::create(['company_id' => $c->id, 'name' => 'S']);
        $project = Project::create(['company_id' => $c->id, 'code' => 'P1', 'name' => 'Site', 'client_id' => $client->id, 'status' => 'active']);
        $this->invoice($c, $client, 'I-1', 1000, 'SAR', 1.0, $project->id);
        $this->invoice($c, $client, 'I-2', 100, 'USD', 3.75, $project->id);
        Bill::create([
            'company_id' => $c->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'posted',
            'bill_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => 50, 'vat_total' => 0, 'total' => 50, 'currency' => 'EUR', 'exchange_rate' => 4.0, 'project_id' => $project->id,
        ]);

        $project = $project->fresh();
        $this->assertSame(1375.0, $project->revenue());
        $this->assertSame(200.0, $project->costs());
    }

    public function test_project_profitability_report_converts_revenue_and_direct_costs(): void
    {
        [$c, $u] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $supplier = Supplier::create(['company_id' => $c->id, 'name' => 'S']);
        $project = Project::create(['company_id' => $c->id, 'code' => 'P1', 'name' => 'Site', 'client_id' => $client->id, 'status' => 'active']);
        $this->invoice($c, $client, 'I-1', 100, 'USD', 3.75, $project->id);
        Bill::create([
            'company_id' => $c->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'posted',
            'bill_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => 50, 'vat_total' => 0, 'total' => 50, 'currency' => 'EUR', 'exchange_rate' => 4.0, 'project_id' => $project->id,
        ]);

        $report = app(\App\Services\Reports\FinancialReportService::class)
            ->projectProfitability($c, now()->startOfMonth(), now()->endOfMonth());

        $row = $report['rows']->first();
        $this->assertSame(375.0, round((float) $row['revenue'], 2));
        $this->assertSame(200.0, round((float) $row['directCosts'], 2));
    }

    public function test_portal_dashboard_totals_are_in_the_base_currency(): void
    {
        [$c] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C', 'portal_enabled' => true]);
        $this->invoice($c, $client, 'I-1', 115, 'SAR', 1.0, null, 50);      // 65 open
        $this->invoice($c, $client, 'I-2', 100, 'USD', 3.75);               // 375 open

        $r = $this->withSession(['portal_client_id' => $client->id])->get(route('portal.dashboard'));

        $r->assertOk();
        $this->assertSame(440.0, round((float) $r->viewData('outstanding'), 2));
        $this->assertSame(490.0, round((float) $r->viewData('totalInvoiced'), 2));
        $this->assertSame(1, $r->viewData('foreignCount'));
        $r->assertSee('Includes 1 foreign-currency documents converted to SAR at their booking rate.');
    }

    public function test_invoice_list_salesperson_totals_are_in_the_base_currency(): void
    {
        [$c, $u] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $sp = \App\Models\Salesperson::create(['company_id' => $c->id, 'name' => 'Sam']);
        $this->invoice($c, $client, 'I-1', 100)->update(['salesperson_id' => $sp->id]);
        $this->invoice($c, $client, 'I-2', 100, 'USD', 3.75)->update(['salesperson_id' => $sp->id, 'vat_total' => 10]);

        $totals = $this->actingAs($u)->get(route('app.invoices.index', ['salesperson_id' => $sp->id]))->viewData('salespersonTotals');

        $this->assertSame(475.0, $totals['total']);
        $this->assertSame(37.5, $totals['vat']);
        $this->assertSame(1, $totals['foreignCount']);
    }

    public function test_dashboard_cards_include_foreign_documents_at_their_booking_rate(): void
    {
        [$c, $u] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'C']);
        $supplier = Supplier::create(['company_id' => $c->id, 'name' => 'S']);
        $this->invoice($c, $client, 'I-1', 1000, 'SAR', 1.0, null, 400);            // 600 open
        $this->invoice($c, $client, 'I-2', 100, 'USD', 3.75, null, 20);             // 80 USD open = 300 SAR
        Bill::create([
            'company_id' => $c->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'posted',
            'bill_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => 50, 'vat_total' => 0, 'total' => 50, 'currency' => 'EUR', 'exchange_rate' => 4.0,
        ]);

        $r = $this->actingAs($u)->get(route('app.dashboard'));

        $r->assertOk();
        $stats = $r->viewData('stats');
        $this->assertSame(1375.0, (float) $stats['total_invoiced']);
        $this->assertSame(900.0, (float) $stats['total_outstanding']);
        $this->assertSame(475.0, (float) $stats['total_paid_this_month']);     // 400 SAR + 20 USD x 3.75
        $this->assertSame(200.0, (float) $stats['total_purchases_this_month']);
        $this->assertSame(2, $stats['foreign_documents']);
        $r->assertSee('Includes 2 foreign-currency documents converted to SAR at their booking rate.');
    }

    public function test_dashboard_charts_and_top_lists_convert_foreign_documents(): void
    {
        [$c, $u] = $this->company();
        $client = Client::create(['company_id' => $c->id, 'name' => 'Big Client']);
        $this->invoice($c, $client, 'I-1', 100);
        $this->invoice($c, $client, 'I-2', 100, 'USD', 3.75);

        $r = $this->actingAs($u)->get(route('app.dashboard'));

        $r->assertOk();
        $charts = $r->viewData('charts');
        $this->assertSame(475.0, (float) collect($charts['topCustomers'])->first()['total']);
        $this->assertSame(475.0, round(array_sum($charts['salesPurchases']['sales']), 2));
    }
}
