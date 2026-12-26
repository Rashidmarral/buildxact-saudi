<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\CostCenterLink;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Reports\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "most expenses today, since nothing yet threads a cost centre onto a
 * bill or expense posting" (FinancialReportService::
 * profitLossByCostCentre()'s own docblock) — CostCenterLink already let a
 * company tag an Invoice or Bill, but nothing ever carried that tag onto
 * the JournalEntryLine rows every cost-centre report actually reads.
 * LedgerPostingService::applyCostCenterLinks() closes that gap at
 * posting time (and CostCenterController::retagPeriod() for an
 * already-posted document).
 */
class CostCenterLedgerWiringTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndOwner(): array
    {
        $company = Company::create(['name' => 'CC Wiring Co.', 'slug' => 'ccwiring-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_a_single_cost_center_link_stamps_an_invoices_revenue_line(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $centre = CostCenter::create(['company_id' => $company->id, 'code' => 'PRJ-1', 'name' => 'Solar', 'type' => 'project', 'is_active' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Jeul Construction']);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-0001',
            'issue_date' => now()->toDateString(), 'status' => 'draft', 'currency' => 'SAR',
            'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150, 'amount_paid' => 0,
        ]);
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $centre->id, 'entity_type' => 'invoice', 'entity_id' => $invoice->id, 'allocation_percent' => 100]);

        $this->actingAs($owner)->post(route('app.invoices.send', $invoice))->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'invoice')->where('source_id', $invoice->id)->firstOrFail();
        $revenueLine = $entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'revenue'))->first();
        $arLine = $entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'asset'))->first();

        $this->assertSame($centre->id, $revenueLine->cost_center_id);
        $this->assertNull($arLine->cost_center_id, 'AR is a balance-sheet control account and must never be tagged.');
    }

    public function test_a_single_cost_center_link_stamps_a_bills_expense_lines(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $centre = CostCenter::create(['company_id' => $company->id, 'code' => 'DEP-1', 'name' => 'Ops', 'type' => 'department', 'is_active' => true]);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'SAED EST']);
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-1',
            'bill_date' => now(), 'status' => 'draft', 'currency' => 'SAR', 'subtotal' => 500, 'vat_total' => 75, 'total' => 575,
        ]);
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $centre->id, 'entity_type' => 'bill', 'entity_id' => $bill->id, 'allocation_percent' => 100]);

        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'bill')->where('source_id', $bill->id)->firstOrFail();
        $expenseLine = $entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'expense'))->first();
        $apLine = $entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'liability'))->first();

        $this->assertSame($centre->id, $expenseLine->cost_center_id);
        $this->assertNull($apLine->cost_center_id, 'AP is a balance-sheet control account and must never be tagged.');
    }

    public function test_an_invoice_without_any_cost_center_link_is_left_entirely_unstamped(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Jeul Construction']);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-0002',
            'issue_date' => now()->toDateString(), 'status' => 'draft', 'currency' => 'SAR',
            'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150, 'amount_paid' => 0,
        ]);

        $this->actingAs($owner)->post(route('app.invoices.send', $invoice))->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'invoice')->where('source_id', $invoice->id)->firstOrFail();
        $this->assertSame(0, $entry->lines()->whereNotNull('cost_center_id')->count());
    }

    public function test_two_links_summing_to_100_percent_split_the_revenue_line_proportionally(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $solar = CostCenter::create(['company_id' => $company->id, 'code' => 'PRJ-1', 'name' => 'Solar', 'type' => 'project', 'is_active' => true]);
        $wind = CostCenter::create(['company_id' => $company->id, 'code' => 'PRJ-2', 'name' => 'Wind', 'type' => 'project', 'is_active' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Jeul Construction']);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-0003',
            'issue_date' => now()->toDateString(), 'status' => 'draft', 'currency' => 'SAR',
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000, 'amount_paid' => 0,
        ]);
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $solar->id, 'entity_type' => 'invoice', 'entity_id' => $invoice->id, 'allocation_percent' => 70]);
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $wind->id, 'entity_type' => 'invoice', 'entity_id' => $invoice->id, 'allocation_percent' => 30]);

        $this->actingAs($owner)->post(route('app.invoices.send', $invoice))->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'invoice')->where('source_id', $invoice->id)->firstOrFail();
        $revenueLines = $entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'revenue'))->get();

        $this->assertCount(2, $revenueLines);
        $this->assertEqualsWithDelta(700.0, (float) $revenueLines->firstWhere('cost_center_id', $solar->id)->credit, 0.01);
        $this->assertEqualsWithDelta(300.0, (float) $revenueLines->firstWhere('cost_center_id', $wind->id)->credit, 0.01);
        $this->assertEqualsWithDelta(1000.0, (float) $revenueLines->sum('credit'), 0.01);
    }

    public function test_links_not_summing_to_100_percent_are_left_unassigned_rather_than_risk_wrong_proportions(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $solar = CostCenter::create(['company_id' => $company->id, 'code' => 'PRJ-1', 'name' => 'Solar', 'type' => 'project', 'is_active' => true]);
        $wind = CostCenter::create(['company_id' => $company->id, 'code' => 'PRJ-2', 'name' => 'Wind', 'type' => 'project', 'is_active' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Jeul Construction']);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-0004',
            'issue_date' => now()->toDateString(), 'status' => 'draft', 'currency' => 'SAR',
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000, 'amount_paid' => 0,
        ]);
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $solar->id, 'entity_type' => 'invoice', 'entity_id' => $invoice->id, 'allocation_percent' => 60]);
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $wind->id, 'entity_type' => 'invoice', 'entity_id' => $invoice->id, 'allocation_percent' => 30]);

        $this->actingAs($owner)->post(route('app.invoices.send', $invoice))->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'invoice')->where('source_id', $invoice->id)->firstOrFail();
        $this->assertSame(0, $entry->lines()->whereNotNull('cost_center_id')->count());
        $this->assertCount(1, $entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'revenue'))->get(), 'No split should happen when percentages are invalid.');
    }

    public function test_retagging_a_period_restamps_an_already_posted_bills_journal_lines(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $oldCentre = CostCenter::create(['company_id' => $company->id, 'code' => 'DEP-1', 'name' => 'Old Dept', 'type' => 'department', 'is_active' => true]);
        $newCentre = CostCenter::create(['company_id' => $company->id, 'code' => 'DEP-2', 'name' => 'New Dept', 'type' => 'department', 'is_active' => true]);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'SAED EST']);
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-2',
            'bill_date' => '2026-03-15', 'status' => 'draft', 'currency' => 'SAR', 'subtotal' => 500, 'vat_total' => 0, 'total' => 500,
        ]);
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $oldCentre->id, 'entity_type' => 'bill', 'entity_id' => $bill->id, 'allocation_percent' => 100]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'bill')->where('source_id', $bill->id)->firstOrFail();
        $this->assertSame($oldCentre->id, $entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'expense'))->first()->cost_center_id);

        $this->actingAs($owner)->post(route('app.cost-centers.retag'), [
            'entity_type' => 'bill', 'cost_center_id' => $newCentre->id,
            'from' => '2026-03-01', 'to' => '2026-03-31',
        ])->assertRedirect();

        $expenseLine = JournalEntryLine::where('id', $entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'expense'))->first()->id)->first();
        $this->assertSame($newCentre->id, $expenseLine->fresh()->cost_center_id);
    }

    public function test_profit_loss_by_cost_centre_now_reflects_a_bills_expense_for_the_first_time(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $centre = CostCenter::create(['company_id' => $company->id, 'code' => 'DEP-1', 'name' => 'Ops', 'type' => 'department', 'is_active' => true]);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'SAED EST']);
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-3',
            'bill_date' => now(), 'status' => 'draft', 'currency' => 'SAR', 'subtotal' => 500, 'vat_total' => 0, 'total' => 500,
        ]);
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $centre->id, 'entity_type' => 'bill', 'entity_id' => $bill->id, 'allocation_percent' => 100]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill));

        $result = app(FinancialReportService::class)->profitLossByCostCentre($company, now()->startOfMonth(), now()->endOfMonth());

        $row = $result['rows']->first(fn ($r) => $r['costCentre']?->id === $centre->id);
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(500.0, $row['expenses'], 0.01);
    }
}
