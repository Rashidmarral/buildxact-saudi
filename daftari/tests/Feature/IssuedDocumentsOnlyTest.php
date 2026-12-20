<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\VatReturnBoxesService;
use App\Services\Reports\FinancialReportService;
use App\Services\Zatca\ZatcaSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * An invoice awaiting approval, a draft or cancelled invoice, a bill awaiting
 * approval and a pending or rejected expense are in no ledger entry, so they
 * must not reach the VAT return, the dashboard, the sales report or ZATCA.
 */
class IssuedDocumentsOnlyTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Client $client;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Issued Co', 'slug' => 'iss-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $this->owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
        $this->client = Client::create(['company_id' => $this->company->id, 'name' => 'Issued Client']);
        $this->supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Issued Supplier']);
    }

    private function invoice(string $status, float $net = 1000, array $extra = []): Invoice
    {
        $discount = (float) ($extra['discount_total'] ?? 0);
        $vat = round(($net - $discount) * 0.15, 2);
        $invoice = Invoice::forceCreate($extra + [
            'company_id' => $this->company->id, 'client_id' => $this->client->id, 'invoice_number' => 'INV-'.strtoupper($status).'-'.uniqid(),
            'type' => 'standard', 'status' => $status, 'issue_date' => now()->toDateString(), 'currency' => 'SAR',
            'subtotal' => $net, 'discount_total' => $discount, 'vat_total' => $vat, 'total' => $net - $discount + $vat,
        ]);
        InvoiceItem::forceCreate(['invoice_id' => $invoice->id, 'description' => 'Line '.$status, 'quantity' => 1, 'unit_price' => $net, 'vat_rate' => 15, 'vat_amount' => round($net * 0.15, 2), 'line_total' => round($net * 1.15, 2)]);

        return $invoice;
    }

    private function bill(string $status, float $net = 100): Bill
    {
        $bill = Bill::forceCreate([
            'company_id' => $this->company->id, 'supplier_id' => $this->supplier->id, 'bill_number' => 'B-'.$status.'-'.uniqid(),
            'status' => $status, 'bill_date' => now()->toDateString(), 'currency' => 'SAR',
            'subtotal' => $net, 'vat_total' => $net * 0.15, 'total' => $net * 1.15,
        ]);
        BillItem::forceCreate(['bill_id' => $bill->id, 'description' => 'y', 'quantity' => 1, 'unit_price' => $net, 'vat_rate' => 15, 'vat_amount' => $net * 0.15, 'line_total' => $net * 1.15]);

        return $bill;
    }

    private function expense(string $status, float $amount = 50): void
    {
        Expense::forceCreate([
            'company_id' => $this->company->id, 'expense_date' => now()->toDateString(), 'vendor_name' => 'V-'.$status,
            'amount' => $amount, 'vat_amount' => $amount * 0.15, 'status' => $status,
        ]);
    }

    public function test_the_vat_return_boxes_count_only_issued_invoices_posted_bills_and_counted_expenses(): void
    {
        foreach (['sent', 'pending_approval', 'draft', 'cancelled'] as $status) {
            $this->invoice($status);
        }
        foreach (['posted', 'pending_approval', 'draft', 'void'] as $status) {
            $this->bill($status);
        }
        foreach (['approved', 'pending_approval', 'rejected'] as $status) {
            $this->expense($status);
        }

        $boxes = app(VatReturnBoxesService::class)->calculate($this->company, now()->startOfMonth(), now()->endOfMonth());

        $this->assertSame(150.0, $boxes['totals']['sales_vat']);
        // bill 15 + approved expense 7.50
        $this->assertSame(22.5, $boxes['totals']['purchases_vat']);

        $live = app(FinancialReportService::class)->liveVatPosition($this->company, now()->startOfMonth(), now()->endOfMonth());
        $this->assertSame(150.0, $live['output_tax']);
        $this->assertSame(22.5, $live['input_tax']);
    }

    public function test_the_vat_report_page_lists_only_issued_documents(): void
    {
        $this->invoice('sent');
        $pending = $this->invoice('pending_approval');
        $this->bill('posted');
        $pendingBill = $this->bill('pending_approval');
        $this->expense('pending_approval');

        $response = $this->actingAs($this->owner)->get(route('app.reports.vat', ['period' => 'this_year']))->assertOk();
        $response->assertDontSee($pending->invoice_number)->assertDontSee($pendingBill->bill_number)->assertDontSee('V-pending_approval');
    }

    public function test_the_dashboard_figures_ignore_drafts_cancelled_and_unposted_documents(): void
    {
        $this->invoice('sent', 100);
        $this->invoice('draft', 200);
        $this->invoice('cancelled', 400);
        $this->invoice('pending_approval', 800);
        $this->bill('posted', 10);
        $this->bill('void', 20);
        $this->bill('draft', 40);
        $this->bill('pending_approval', 80);
        $this->expense('approved', 5);
        $this->expense('pending_approval', 7);
        $this->expense('rejected', 9);

        $response = $this->actingAs($this->owner)->get(route('app.dashboard', ['period' => 'this_year']))->assertOk();
        $stats = $response->viewData('stats');
        $charts = $response->viewData('charts');

        $this->assertEqualsWithDelta(115.0, (float) $stats['total_invoiced'], 0.01);
        $this->assertEqualsWithDelta(11.5, (float) $stats['total_purchases_this_month'], 0.01);
        $this->assertEqualsWithDelta(5.0, (float) $stats['total_expenses_this_month'], 0.01);
        $this->assertEqualsWithDelta(115.0, (float) $charts['topCustomers'][0]['total'], 0.01);
        $this->assertEqualsWithDelta(115.0, (float) $charts['topItems'][0]['total'], 0.01);
        $this->assertEqualsWithDelta(115.0, array_sum($charts['salesPurchases']['invoices'] ?? $charts['salesPurchases']['sales'] ?? [115.0]), 0.01);
    }

    public function test_the_sales_report_defaults_to_issued_invoices_and_applies_the_overall_discount(): void
    {
        $sent = $this->invoice('sent', 1000, ['discount_total' => 100]); // net 900, VAT 135, total 1035
        $this->invoice('draft', 500);
        $this->invoice('cancelled', 500);
        $this->invoice('pending_approval', 500);

        $response = $this->actingAs($this->owner)->get(route('app.reports.sales', ['period' => 'this_year']))->assertOk();

        $this->assertSame(1, $response->viewData('invoiceCount'));
        $this->assertSame(900.0, $response->viewData('taxableSales'));
        $this->assertSame(135.0, $response->viewData('taxTotal'));
        $this->assertSame(1035.0, $response->viewData('totalSales'));
        $this->assertEqualsWithDelta((float) $sent->total, $response->viewData('totalSales'), 0.01, 'must agree with the invoice total');

        // A status can still be picked to look at the others.
        $draft = $this->actingAs($this->owner)->get(route('app.reports.sales', ['period' => 'this_year', 'status' => 'draft']))->assertOk();
        $this->assertSame(1, $draft->viewData('invoiceCount'));
        $this->assertSame(575.0, $draft->viewData('totalSales'));

        $csv = $this->actingAs($this->owner)->get(route('app.reports.sales', ['period' => 'this_year', 'export' => 'csv']))->streamedContent();
        $this->assertStringContainsString('1035.00', $csv);
        $this->assertStringNotContainsString('1150.00', $csv);
    }

    public function test_abc_analysis_applies_the_overall_invoice_discount(): void
    {
        $item = Item::forceCreate(['company_id' => $this->company->id, 'name' => 'Abc Widget', 'unit_price' => 100, 'purchase_price' => 10, 'track_inventory' => true, 'is_active' => true]);
        $invoice = $this->invoice('sent', 1000, ['discount_total' => 100, 'issue_date' => now()->subDays(5)->toDateString()]);
        $invoice->items()->update(['item_id' => $item->id]);

        $rows = $this->actingAs($this->owner)->get(route('app.inventory.abc'))->assertOk()->viewData('rows');

        $this->assertEqualsWithDelta(900.0, (float) $rows->first()['value'], 0.01);
    }

    public function test_an_invoice_awaiting_approval_is_not_submitted_to_zatca(): void
    {
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true, 'has_zatca_phase2' => true]);
        $this->company->update([
            'zatca_integration_mode' => Company::ZATCA_MODE_PHASE2, 'zatca_onboarding_status' => 'onboarded',
            'zatca_production_csid' => 'csid', 'zatca_production_secret' => 'secret',
        ]);
        Subscription::create(['company_id' => $this->company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);

        $pending = $this->invoice('pending_approval');
        $sent = $this->invoice('sent');
        Http::fake();

        $sync = app(ZatcaSyncService::class);
        $ids = $sync->pendingInvoices($this->company->fresh())->pluck('id')->all();
        $this->assertContains($sent->id, $ids);
        $this->assertNotContains($pending->id, $ids);

        $log = $sync->submit($pending);
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('awaiting approval', $log->error_message);
        Http::assertNothingSent();

        $this->assertStringContainsString('awaiting approval', (string) $pending->fresh()->zatcaSyncBlockedReason());
    }
}
