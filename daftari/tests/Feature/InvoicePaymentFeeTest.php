<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoicePaymentFeeTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $user = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Acme']);
        $invoice = Invoice::forceCreate([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1', 'type' => 'standard',
            'status' => 'sent', 'issue_date' => now(), 'due_date' => now()->addDays(10),
            'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'amount_paid' => 0, 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);

        return [$company, $user, $invoice];
    }

    public function test_fee_is_booked_as_expense_and_invoice_is_paid_in_full(): void
    {
        [$company, $user, $invoice] = $this->invoice();

        $this->actingAs($user)->post(route('app.invoices.payments.store', $invoice), [
            'amount' => 115, 'paid_at' => now()->toDateString(), 'method' => 'card', 'fee_amount' => 3.45,
        ])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertEqualsWithDelta(115.0, (float) $invoice->amount_paid, 0.001);

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'invoice_payment')->firstOrFail();
        $lines = $entry->lines;
        $this->assertEqualsWithDelta(115.0, (float) $lines->sum('credit'), 0.001);
        $this->assertEqualsWithDelta(115.0, (float) $lines->sum('debit'), 0.001);
        $feeAccountId = \App\Models\AccountMapping::where('company_id', $company->id)->where('key', 'CARD_PROCESSING_FEE_EXPENSE')->value('account_id');
        $this->assertEqualsWithDelta(3.45, (float) $lines->where('account_id', $feeAccountId)->sum('debit'), 0.001);
    }

    public function test_no_fee_posts_exactly_as_before_and_fee_must_be_below_amount(): void
    {
        [$company, $user, $invoice] = $this->invoice();

        $this->actingAs($user)->from('/x')->post(route('app.invoices.payments.store', $invoice), [
            'amount' => 50, 'paid_at' => now()->toDateString(), 'fee_amount' => 50,
        ])->assertSessionHasErrors('fee_amount');
        $this->assertSame(0, $invoice->invoicePayments()->count());

        $this->actingAs($user)->post(route('app.invoices.payments.store', $invoice), ['amount' => 50, 'paid_at' => now()->toDateString()])
            ->assertSessionHasNoErrors();
        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'invoice_payment')->firstOrFail();
        $this->assertCount(2, $entry->lines);
    }

    public function test_editing_a_payment_reposts_with_the_new_fee(): void
    {
        [$company, $user, $invoice] = $this->invoice();
        $this->actingAs($user)->post(route('app.invoices.payments.store', $invoice), ['amount' => 115, 'paid_at' => now()->toDateString(), 'method' => 'card']);
        $payment = $invoice->invoicePayments()->firstOrFail();

        $this->actingAs($user)->put(route('app.invoices.payments.update', [$invoice, $payment]), [
            'amount' => 115, 'paid_at' => now()->toDateString(), 'method' => 'card', 'fee_amount' => 2,
        ])->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(2.0, (float) $payment->fresh()->fee_amount, 0.001);
        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'invoice_payment')->get();
        $this->assertCount(1, $entry);
        $this->assertCount(3, $entry->first()->lines);
    }
}
