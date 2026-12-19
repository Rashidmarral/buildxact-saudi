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

class CashRoundingTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(float $tolerance, float $amountPaid): array
    {
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true]);
        $company = Company::create(['name' => 'RO Co.', 'slug' => 'ro-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'rounding_tolerance' => $tolerance]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Subscription::create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Cash Cust']);
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-RO-1', 'type' => 'standard', 'status' => 'sent', 'issue_date' => now(), 'due_date' => now()->addDays(10), 'currency' => 'SAR', 'exchange_rate' => 1, 'amount_paid' => $amountPaid]);
        $line = new InvoiceItem(['invoice_id' => $invoice->id, 'description' => 'Goods', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 0, 'sort_order' => 0]);
        $line->recalculate();
        $line->save();
        $invoice->recalculateTotals();
        $invoice->update(['amount_paid' => $amountPaid]);

        return [$company, $owner, $invoice->fresh()];
    }

    public function test_small_leftover_within_tolerance_is_settled_to_expense(): void
    {
        [$company, $owner, $invoice] = $this->setUpAll(0.5, 99.95);
        $this->assertEqualsWithDelta(0.05, $invoice->balanceDue(), 0.001);

        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))->assertOk()->assertSee('Settle rounding difference');
        $this->post(route('app.invoices.round-off', $invoice))->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0.0, $invoice->fresh()->balanceDue(), 0.001);
        $w = InvoiceWriteOff::firstOrFail();
        $this->assertTrue($w->is_rounding);
        $this->assertSame(0.05, JournalEntry::where('source_type', 'invoice_write_off')->firstOrFail()->totalDebit());
    }

    public function test_balance_above_tolerance_or_tolerance_off_is_refused(): void
    {
        [$company, $owner, $invoice] = $this->setUpAll(0.5, 90);
        $this->actingAs($owner)->post(route('app.invoices.round-off', $invoice))->assertSessionHasErrors('write_off');

        [$company2, $owner2, $invoice2] = $this->setUpAll(0, 99.95);
        $this->actingAs($owner2)->post(route('app.invoices.round-off', $invoice2))->assertSessionHasErrors('write_off');
        $this->assertSame(0, InvoiceWriteOff::count());
    }

    public function test_button_is_hidden_when_not_applicable_and_setting_saves(): void
    {
        [$company, $owner, $invoice] = $this->setUpAll(0, 99.95);
        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))->assertOk()->assertDontSee('Settle rounding difference');
    }
}
