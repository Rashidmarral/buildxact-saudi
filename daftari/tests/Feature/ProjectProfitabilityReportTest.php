<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectCost;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Create a report that groups Revenue and Expenses by Project ID. It
 * must calculate the Gross Profit per project by subtracting COGS
 * (Subbase, Asphalt) and Direct Costs from the Project Revenue." —
 * Project::revenue()/costs()/margin() already exist for a single
 * project's own all-time overview tab, but nothing listed every project
 * company-wide for one period, and costs() lumps everything into one
 * figure. This report keeps the same three cost sources but splits them
 * apart (ProjectCost as COGS — a subbase/asphalt delivery is a
 * 'materials' ProjectCost; posted Bills as Direct Costs; Expense as
 * Operating Expenses, kept out of Gross Profit) and scopes every figure
 * to the selected period instead of all-time.
 */
class ProjectProfitabilityReportTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndOwner(): array
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_gross_profit_subtracts_cogs_and_direct_costs_from_revenue(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $project = Project::create(['company_id' => $company->id, 'code' => 'PRJ-1', 'name' => 'Al-Jumum Road Works', 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Jeul Construction']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'SAED EST']);

        // Revenue: a 100,000 invoice billed to the project this period.
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'project_id' => $project->id, 'invoice_number' => 'INV-1',
            'issue_date' => now()->toDateString(), 'status' => 'sent', 'currency' => 'SAR',
            'subtotal' => 100000, 'vat_total' => 0, 'total' => 100000,
        ]);
        app(LedgerPostingService::class)->postInvoiceIssued($invoice->fresh());

        // COGS: 30,000 of asphalt/subbase materials posted as direct ProjectCost entries.
        ProjectCost::create(['project_id' => $project->id, 'cost_head' => 'materials', 'cost_date' => now()->toDateString(), 'description' => 'Subbase', 'amount' => 20000]);
        ProjectCost::create(['project_id' => $project->id, 'cost_head' => 'materials', 'cost_date' => now()->toDateString(), 'description' => 'Asphalt', 'amount' => 10000]);

        // Direct Costs: a 15,000 subcontractor bill tied to the project.
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'project_id' => $project->id, 'bill_number' => 'BILL-1',
            'bill_date' => now(), 'status' => 'posted', 'currency' => 'SAR', 'subtotal' => 15000, 'vat_total' => 0, 'total' => 15000,
        ]);
        app(LedgerPostingService::class)->postBillPosted($bill->fresh());

        // Operating Expenses: a 5,000 project-tagged overhead expense — kept out of Gross Profit, only hits Net Profit.
        Expense::create([
            'company_id' => $company->id, 'project_id' => $project->id, 'vendor_name' => 'Site Office Supplies', 'description' => 'Overhead',
            'amount' => 5000, 'gross_amount' => 5000, 'vat_amount' => 0, 'tax_category' => 'standard_15',
            'expense_date' => now()->toDateString(), 'status' => 'approved',
        ]);

        $page = $this->actingAs($owner)->get(route('app.reports.project-profitability'));

        $page->assertOk();
        $page->assertSee('PRJ-1');
        $page->assertSee('100,000.00');
        $page->assertSee('30,000.00');
        $page->assertSee('15,000.00');
        $page->assertSee('55,000.00'); // Gross profit: 100,000 - 30,000 - 15,000.
        $page->assertSee('5,000.00');
        $page->assertSee('50,000.00'); // Net profit: 55,000 - 5,000.
    }

    public function test_a_project_with_no_activity_in_the_period_is_left_out(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        Project::create(['company_id' => $company->id, 'code' => 'PRJ-IDLE', 'name' => 'Idle Project', 'status' => 'active']);

        $page = $this->actingAs($owner)->get(route('app.reports.project-profitability'));

        $page->assertOk();
        $page->assertDontSee('PRJ-IDLE');
        $page->assertSee(__('No project had revenue, costs, or expenses in this period.'));
    }

    public function test_a_draft_invoice_and_a_draft_bill_do_not_count(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $project = Project::create(['company_id' => $company->id, 'code' => 'PRJ-2', 'name' => 'Draft-Only Project', 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);

        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'project_id' => $project->id, 'invoice_number' => 'INV-DRAFT',
            'issue_date' => now()->toDateString(), 'status' => 'draft', 'currency' => 'SAR', 'subtotal' => 9000, 'vat_total' => 0, 'total' => 9000,
        ]);
        Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'project_id' => $project->id, 'bill_number' => 'BILL-DRAFT',
            'bill_date' => now(), 'status' => 'draft', 'currency' => 'SAR', 'subtotal' => 4000, 'vat_total' => 0, 'total' => 4000,
        ]);

        $page = $this->actingAs($owner)->get(route('app.reports.project-profitability'));

        $page->assertOk();
        $page->assertDontSee('PRJ-2');
    }

    public function test_the_report_can_be_exported_as_csv_and_pdf(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $project = Project::create(['company_id' => $company->id, 'code' => 'PRJ-3', 'name' => 'Export Test Project', 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);

        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'project_id' => $project->id, 'invoice_number' => 'INV-3',
            'issue_date' => now()->toDateString(), 'status' => 'sent', 'currency' => 'SAR', 'subtotal' => 20000, 'vat_total' => 0, 'total' => 20000,
        ]);
        app(LedgerPostingService::class)->postInvoiceIssued($invoice->fresh());

        $csv = $this->actingAs($owner)->get(route('app.reports.project-profitability', ['export' => 'csv']));
        $csv->assertOk();
        $csvBody = str_replace("\xEF\xBB\xBF", '', $csv->streamedContent());
        $this->assertStringContainsString('PRJ-3', $csvBody);
        $this->assertStringContainsString('20000.00', $csvBody);

        $excel = $this->actingAs($owner)->get(route('app.reports.project-profitability', ['export' => 'excel']));
        $excel->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $pdf = $this->actingAs($owner)->get(route('app.reports.project-profitability', ['export' => 'pdf']));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_gross_margin_percent_is_null_when_a_project_has_costs_but_no_revenue(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $project = Project::create(['company_id' => $company->id, 'code' => 'PRJ-4', 'name' => 'Pre-Revenue Project', 'status' => 'active']);
        ProjectCost::create(['project_id' => $project->id, 'cost_head' => 'materials', 'cost_date' => now()->toDateString(), 'description' => 'Mobilization', 'amount' => 3000]);

        $page = $this->actingAs($owner)->get(route('app.reports.project-profitability'));

        $page->assertOk();
        $page->assertSee('PRJ-4');
        $page->assertSee('—');
    }
}
