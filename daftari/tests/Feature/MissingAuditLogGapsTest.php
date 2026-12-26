<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Project;
use App\Models\ProjectBudgetLine;
use App\Models\ProjectChangeOrder;
use App\Models\PurchaseReturn;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * void/approve/reject/delete actions that mutate real financial or
 * project records but never wrote an AuditLog entry, unlike their
 * siblings (bill.void, invoice.cancel, purchase_order.void,
 * credit_note.void, debit_note.void).
 */
class MissingAuditLogGapsTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Audit Gaps Co.', 'slug' => 'audit-gaps-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_voiding_a_purchase_return_writes_an_audit_log_entry(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-1',
            'bill_date' => now(), 'due_date' => now()->addDays(30), 'status' => 'posted', 'currency' => 'SAR',
        ]);
        $bill->items()->create(['description' => 'Steel beams', 'quantity' => 4, 'unit_price' => 250, 'vat_rate' => 15, 'vat_amount' => 150, 'line_total' => 1150]);
        $bill->recalculateTotals();
        $bill->save();

        $this->actingAs($owner)->post(route('app.purchase-returns.store'), [
            'bill_id' => $bill->id,
            'issue_date' => now()->toDateString(),
            'items' => [['description' => 'Steel beams', 'quantity' => 2, 'unit_price' => 250, 'vat_rate' => 15]],
        ])->assertSessionDoesntHaveErrors();

        $purchaseReturn = PurchaseReturn::latest('id')->first();

        $this->actingAs($owner)->post(route('app.purchase-returns.void', $purchaseReturn))->assertSessionDoesntHaveErrors();

        $this->assertSame('void', $purchaseReturn->fresh()->status);
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'purchase_return.void')->where('description', 'like', '%'.$purchaseReturn->return_number.'%')->exists());
    }

    public function test_marking_a_quotation_accepted_writes_an_audit_log_entry(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);
        $quotation = Quotation::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'quotation_number' => 'QUO-1',
            'issue_date' => now(), 'status' => 'issued', 'currency' => 'SAR',
        ]);

        $this->actingAs($owner)->post(route('app.quotations.accept', $quotation))->assertSessionDoesntHaveErrors();

        $this->assertSame('accepted', $quotation->fresh()->status);
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'quotation.mark_accepted')->where('description', 'like', '%QUO-1%')->exists());
    }

    public function test_marking_a_quotation_rejected_writes_an_audit_log_entry(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);
        $quotation = Quotation::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'quotation_number' => 'QUO-2',
            'issue_date' => now(), 'status' => 'issued', 'currency' => 'SAR',
        ]);

        $this->actingAs($owner)->post(route('app.quotations.reject', $quotation))->assertSessionDoesntHaveErrors();

        $this->assertSame('rejected', $quotation->fresh()->status);
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'quotation.mark_rejected')->where('description', 'like', '%QUO-2%')->exists());
    }

    public function test_creating_approving_rejecting_and_deleting_a_change_order_each_write_an_audit_log_entry(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $project = Project::create(['company_id' => $company->id, 'code' => 'PRJ-1', 'name' => 'Test Project', 'status' => 'active', 'contract_value' => 100000]);

        $this->actingAs($owner)->post(route('app.projects.change-orders.store', $project), [
            'title' => 'Add drainage works', 'amount' => 25000,
        ])->assertSessionDoesntHaveErrors();
        $changeOrder = ProjectChangeOrder::first();
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'project_change_order.create')->exists());

        $this->actingAs($owner)->post(route('app.projects.change-orders.approve', [$project, $changeOrder]))->assertSessionDoesntHaveErrors();
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'project_change_order.approve')->exists());

        $changeOrder2 = $project->changeOrders()->create(['change_order_number' => 'CO-00002', 'title' => 'Rejected one', 'amount' => 5000, 'status' => 'draft']);
        $this->actingAs($owner)->post(route('app.projects.change-orders.reject', [$project, $changeOrder2]))->assertSessionDoesntHaveErrors();
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'project_change_order.reject')->exists());

        $changeOrder3 = $project->changeOrders()->create(['change_order_number' => 'CO-00003', 'title' => 'Deleted one', 'amount' => 1000, 'status' => 'draft']);
        $this->actingAs($owner)->delete(route('app.projects.change-orders.destroy', [$project, $changeOrder3]))->assertSessionDoesntHaveErrors();
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'project_change_order.delete')->exists());
    }

    public function test_creating_approving_and_deleting_a_budget_line_each_write_an_audit_log_entry(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $project = Project::create(['company_id' => $company->id, 'code' => 'PRJ-2', 'name' => 'Budget Project', 'status' => 'active', 'contract_value' => 100000]);

        $this->actingAs($owner)->post(route('app.projects.budget-lines.store', $project), [
            'cost_head' => Project::COST_HEADS[0], 'budgeted_amount' => 5000,
        ])->assertSessionDoesntHaveErrors();
        $budgetLine = ProjectBudgetLine::first();
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'project_budget_line.create')->exists());

        $this->actingAs($owner)->post(route('app.projects.budget-lines.approve', [$project, $budgetLine]))->assertSessionDoesntHaveErrors();
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'project_budget_line.approve')->exists());

        $this->actingAs($owner)->delete(route('app.projects.budget-lines.destroy', [$project, $budgetLine]))->assertSessionDoesntHaveErrors();
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'project_budget_line.delete')->exists());
    }
}
