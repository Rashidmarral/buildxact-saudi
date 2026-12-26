<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\CostCenterLink;
use App\Models\Expense;
use App\Models\ExpenseClaim;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\RecurringExpense;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Reports\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cost centres can be chosen straight on the invoice, bill, expense, expense
 * claim and recurring-expense forms, and direct expenses now reach the
 * cost-centre ledger lines (they used to sit in "Unassigned").
 */
class CostCentreOnFormsTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'CC Forms Co.', 'slug' => 'ccf-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $centre = CostCenter::create(['company_id' => $company->id, 'code' => 'OPS', 'name' => 'Operations', 'type' => 'department', 'is_active' => true]);
        $this->actingAs($owner);

        return [$company, $owner, $centre];
    }

    public function test_an_invoice_form_saves_and_changes_its_cost_centre(): void
    {
        [$company, , $centre] = $this->setUpCompany();
        $other = CostCenter::create(['company_id' => $company->id, 'code' => 'HQ', 'name' => 'Head office', 'type' => 'department', 'is_active' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Noor']);
        $payload = ['client_id' => $client->id, 'type' => 'standard', 'issue_date' => '2026-03-01', 'due_date' => '2026-03-31',
            'items' => [['description' => 'Work', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15]]];

        $this->post(route('app.invoices.store'), $payload + ['cost_center_id' => $centre->id])->assertSessionDoesntHaveErrors();
        $invoice = Invoice::firstOrFail();
        $link = CostCenterLink::where('entity_type', 'invoice')->where('entity_id', $invoice->id)->get();
        $this->assertCount(1, $link);
        $this->assertSame($centre->id, $link->first()->cost_center_id);
        $this->assertEquals(100, (float) $link->first()->allocation_percent);

        $this->put(route('app.invoices.update', $invoice), $payload + ['cost_center_id' => $other->id])->assertSessionDoesntHaveErrors();
        $this->assertSame([$other->id], CostCenterLink::where('entity_type', 'invoice')->where('entity_id', $invoice->id)->pluck('cost_center_id')->all());

        $this->put(route('app.invoices.update', $invoice), $payload + ['cost_center_id' => ''])->assertSessionDoesntHaveErrors();
        $this->assertSame(0, CostCenterLink::where('entity_type', 'invoice')->where('entity_id', $invoice->id)->count());
    }

    public function test_saving_an_invoice_without_the_field_leaves_an_existing_split_alone(): void
    {
        [$company, , $centre] = $this->setUpCompany();
        $other = CostCenter::create(['company_id' => $company->id, 'code' => 'HQ', 'name' => 'Head office', 'type' => 'department', 'is_active' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Noor']);
        $this->post(route('app.invoices.store'), ['client_id' => $client->id, 'type' => 'standard', 'issue_date' => '2026-03-01',
            'items' => [['description' => 'Work', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15]]])->assertSessionDoesntHaveErrors();
        $invoice = Invoice::firstOrFail();
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $centre->id, 'entity_type' => 'invoice', 'entity_id' => $invoice->id, 'allocation_percent' => 60]);
        CostCenterLink::create(['company_id' => $company->id, 'cost_center_id' => $other->id, 'entity_type' => 'invoice', 'entity_id' => $invoice->id, 'allocation_percent' => 40]);

        $this->put(route('app.invoices.update', $invoice), ['client_id' => $client->id, 'type' => 'standard', 'issue_date' => '2026-03-01',
            'items' => [['description' => 'Work', 'quantity' => 2, 'unit_price' => 100, 'vat_rate' => 15]]])->assertSessionDoesntHaveErrors();

        $this->assertSame(2, CostCenterLink::where('entity_type', 'invoice')->where('entity_id', $invoice->id)->count());
        $this->get(route('app.invoices.edit', $invoice))->assertOk()->assertSee('Split across 2 cost centres');
    }

    public function test_a_bill_form_saves_its_cost_centre_and_posting_tags_the_ledger(): void
    {
        [$company, , $centre] = $this->setUpCompany();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'SAED EST']);

        $this->post(route('app.bills.store'), ['supplier_id' => $supplier->id, 'bill_date' => now()->toDateString(), 'cost_center_id' => $centre->id,
            'items' => [['description' => 'Parts', 'quantity' => 1, 'unit_price' => 500, 'vat_rate' => 15]]])->assertSessionDoesntHaveErrors();
        $bill = Bill::firstOrFail();
        $this->assertSame($centre->id, CostCenterLink::where('entity_type', 'bill')->where('entity_id', $bill->id)->value('cost_center_id'));

        $this->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();
        $entry = JournalEntry::where('source_type', 'bill')->where('source_id', $bill->id)->firstOrFail();
        $this->assertTrue($entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'expense'))->where('cost_center_id', $centre->id)->exists());
    }

    public function test_a_direct_expense_tags_its_ledger_line_and_shows_in_the_cost_centre_report(): void
    {
        [$company, , $centre] = $this->setUpCompany();

        $this->post(route('app.expenses.store'), ['gross_amount' => 115, 'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(),
            'description' => 'Office rent', 'cost_center_id' => $centre->id])->assertSessionDoesntHaveErrors();
        $expense = Expense::firstOrFail();
        $this->assertSame($centre->id, $expense->cost_center_id);

        $entry = JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->firstOrFail();
        $debit = $entry->lines()->where('debit', '>', 0)->whereHas('account', fn ($q) => $q->where('type', 'expense'))->firstOrFail();
        $this->assertSame($centre->id, $debit->cost_center_id);
        $this->assertNull($entry->lines()->whereHas('account', fn ($q) => $q->where('type', 'liability'))->first()?->cost_center_id, 'Payable and VAT lines stay untagged.');

        $report = app(FinancialReportService::class)->profitLossByCostCentre($company, now()->startOfYear(), now()->endOfYear());
        $row = $report['rows']->first(fn ($r) => $r['costCentre']?->id === $centre->id);
        $this->assertNotNull($row);
        $this->assertEquals(100.0, $row['expenses']);
        $unassigned = $report['rows']->first(fn ($r) => $r['costCentre'] === null);
        $this->assertEquals(0.0, $unassigned['expenses']);
    }

    public function test_editing_a_posted_expense_moves_its_cost_centre_on_the_reposted_entry(): void
    {
        [$company, , $centre] = $this->setUpCompany();
        $other = CostCenter::create(['company_id' => $company->id, 'code' => 'HQ', 'name' => 'Head office', 'type' => 'department', 'is_active' => true]);
        $payload = ['gross_amount' => 115, 'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(), 'description' => 'Fuel'];
        $this->post(route('app.expenses.store'), $payload + ['cost_center_id' => $centre->id])->assertSessionDoesntHaveErrors();
        $expense = Expense::firstOrFail();

        $this->put(route('app.expenses.update', $expense), $payload + ['cost_center_id' => $other->id])->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->firstOrFail();
        $this->assertSame($other->id, $entry->lines()->where('debit', '>', 0)->whereHas('account', fn ($q) => $q->where('type', 'expense'))->value('cost_center_id'));
    }

    public function test_the_required_on_expenses_switch_now_covers_direct_expenses(): void
    {
        [$company, , $centre] = $this->setUpCompany();
        $company->update(['cost_center_required_on_expenses' => true]);
        $payload = ['gross_amount' => 115, 'tax_category' => 'standard_15', 'expense_date' => now()->toDateString()];

        $this->post(route('app.expenses.store'), $payload)->assertSessionHasErrors('cost_center_id');
        $this->assertSame(0, Expense::count());

        $this->post(route('app.expenses.store'), $payload + ['cost_center_id' => $centre->id])->assertSessionDoesntHaveErrors();
        $this->assertSame(1, Expense::count());
    }

    public function test_the_required_switch_does_not_block_expenses_when_no_cost_centre_exists(): void
    {
        [$company, , $centre] = $this->setUpCompany();
        $company->update(['cost_center_required_on_expenses' => true]);
        $centre->update(['is_active' => false]);

        $this->post(route('app.expenses.store'), ['gross_amount' => 115, 'tax_category' => 'standard_15', 'expense_date' => now()->toDateString()])
            ->assertSessionDoesntHaveErrors();
        $this->assertSame(1, Expense::count());
    }

    public function test_another_companys_cost_centre_is_rejected(): void
    {
        $this->setUpCompany();
        $foreign = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $theirs = CostCenter::create(['company_id' => $foreign->id, 'code' => 'X', 'name' => 'Theirs', 'type' => 'department', 'is_active' => true]);

        $this->post(route('app.expenses.store'), ['gross_amount' => 115, 'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(),
            'cost_center_id' => $theirs->id])->assertSessionHasErrors('cost_center_id');
        $this->assertSame(0, Expense::count());
    }

    public function test_an_approved_expense_claim_passes_its_cost_centre_to_every_expense(): void
    {
        [$company, $owner, $centre] = $this->setUpCompany();

        $this->post(route('app.expense-claims.store'), ['title' => 'Site visit', 'cost_center_id' => $centre->id, 'action' => 'draft',
            'items' => [['expense_date' => now()->toDateString(), 'description' => 'Taxi', 'gross_amount' => 115, 'tax_category' => 'standard_15']],
        ])->assertSessionDoesntHaveErrors();
        $claim = ExpenseClaim::firstOrFail();
        $this->assertSame($centre->id, $claim->cost_center_id);

        $this->post(route('app.expense-claims.submit', $claim))->assertSessionDoesntHaveErrors();
        // The submitter can't approve their own claim — a second owner does.
        $approver = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($approver)->post(route('app.expense-claims.approve', $claim->fresh()))->assertSessionDoesntHaveErrors();

        $expense = Expense::firstOrFail();
        $this->assertSame($centre->id, $expense->cost_center_id);
        $entry = JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->firstOrFail();
        $this->assertTrue($entry->lines()->where('cost_center_id', $centre->id)->exists());
    }

    public function test_a_recurring_expense_generates_expenses_with_its_cost_centre(): void
    {
        [$company, $owner, $centre] = $this->setUpCompany();
        $recurring = RecurringExpense::forceCreate([
            'company_id' => $company->id, 'created_by' => $owner->id, 'title' => 'Rent', 'cost_center_id' => $centre->id,
            'gross_amount' => 1150, 'tax_category' => 'standard_15', 'frequency' => 'monthly',
            'start_date' => now()->toDateString(), 'next_run_date' => now()->toDateString(), 'status' => 'active',
        ]);

        $recurring->generateExpense();

        $this->assertSame($centre->id, Expense::firstOrFail()->cost_center_id);
    }

    public function test_the_forms_offer_the_dropdown_only_when_a_cost_centre_exists(): void
    {
        [$company, , $centre] = $this->setUpCompany();

        $this->get(route('app.expenses.create'))->assertOk()->assertSee('name="cost_center_id"', false);
        $this->get(route('app.invoices.create'))->assertOk()->assertSee('name="cost_center_id"', false);
        $this->get(route('app.bills.create'))->assertOk()->assertSee('name="cost_center_id"', false);
        $this->get(route('app.expense-claims.create'))->assertOk()->assertSee('name="cost_center_id"', false);

        $centre->update(['is_active' => false]);
        $this->get(route('app.expenses.create'))->assertOk()->assertDontSee('name="cost_center_id"', false);
    }
}
