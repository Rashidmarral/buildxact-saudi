<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceWriteOff;
use App\Models\JournalEntry;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceWriteOffTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true]);
        $company = Company::create(['name' => 'WO Co.', 'slug' => 'wo-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Subscription::create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Defaulter']);
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-WO-1', 'type' => 'standard', 'status' => 'sent', 'issue_date' => now()->subMonths(6), 'due_date' => now()->subMonths(5), 'currency' => 'SAR', 'exchange_rate' => 1, 'amount_paid' => 0]);
        $line = new InvoiceItem(['invoice_id' => $invoice->id, 'description' => 'Work', 'quantity' => 1, 'unit_price' => 1000, 'vat_rate' => 0, 'sort_order' => 0]);
        $line->recalculate();
        $line->save();
        $invoice->recalculateTotals();
        $expense = Account::create(['company_id' => $company->id, 'code' => '5990', 'name' => 'Bad Debts', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);

        return [$company, $owner, $client, $invoice->fresh(), $expense];
    }

    public function test_write_off_posts_expense_vs_receivable_and_clears_the_balance(): void
    {
        [, $owner, $client, $invoice, $expense] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.invoices.write-offs.store', $invoice), [
            'amount' => 400, 'expense_account_id' => $expense->id, 'written_off_on' => now()->toDateString(), 'reason' => 'Client insolvent',
        ])->assertSessionHasNoErrors();

        $invoice = $invoice->fresh();
        $this->assertSame(600.0, $invoice->balanceDue());
        $entry = JournalEntry::where('source_type', 'invoice_write_off')->firstOrFail();
        $this->assertSame($expense->id, $entry->lines->firstWhere('debit', '>', 0)->account_id);
        $this->assertSame($client->fresh()->glAccount()->id, $entry->lines->firstWhere('credit', '>', 0)->account_id);
        $this->assertSame(400.0, $entry->totalDebit());
    }

    public function test_cannot_write_off_more_than_the_balance(): void
    {
        [, $owner, , $invoice, $expense] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.invoices.write-offs.store', $invoice), [
            'amount' => 1500, 'expense_account_id' => $expense->id, 'written_off_on' => now()->toDateString(), 'reason' => 'x',
        ])->assertSessionHasErrors('amount');
        $this->assertSame(0, InvoiceWriteOff::count());
    }

    public function test_a_written_off_invoice_leaves_overdue_and_reversal_restores_it(): void
    {
        [, $owner, , $invoice, $expense] = $this->setUpAll();
        $this->assertTrue($invoice->isOverdue());

        $this->actingAs($owner)->post(route('app.invoices.write-offs.store', $invoice), [
            'amount' => 1000, 'expense_account_id' => $expense->id, 'written_off_on' => now()->toDateString(), 'reason' => 'Uncollectable',
        ]);
        $this->assertSame(0.0, $invoice->fresh()->balanceDue());
        $this->assertFalse($invoice->fresh()->isOverdue());

        $writeOff = InvoiceWriteOff::firstOrFail();
        $this->post(route('app.invoices.write-offs.reverse', [$invoice, $writeOff]))->assertSessionHasNoErrors();

        $this->assertSame(1000.0, $invoice->fresh()->balanceDue());
        $this->assertSame('reversed', $writeOff->fresh()->status);
        $this->assertSame(1, JournalEntry::where('source_type', 'invoice_write_off_reversal')->count());
        // can't reverse twice
        $this->post(route('app.invoices.write-offs.reverse', [$invoice, $writeOff]))->assertNotFound();
    }

    public function test_locked_period_blocks_the_write_off_atomically(): void
    {
        [$company, $owner, , $invoice, $expense] = $this->setUpAll();
        $company->update(['accounting_lock_date' => now()->toDateString()]);

        $this->actingAs($owner)->post(route('app.invoices.write-offs.store', $invoice), [
            'amount' => 100, 'expense_account_id' => $expense->id, 'written_off_on' => now()->toDateString(), 'reason' => 'x',
        ])->assertSessionHasErrors('write_off');
        $this->assertSame(0, InvoiceWriteOff::count());
        $this->assertSame(1000.0, $invoice->fresh()->balanceDue());
    }

    public function test_invoice_page_renders_the_write_off_section(): void
    {
        [, $owner, , $invoice] = $this->setUpAll();
        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))->assertOk()->assertSee('Bad debt write-off');
    }
}
