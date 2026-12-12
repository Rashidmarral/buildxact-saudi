<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\ReceiptVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerDepositTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'CD Co.', 'slug' => 'cd-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Depositor']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 0]);

        return [$company, $owner, $client, $bank];
    }

    private function payload(Client $client, BankAccount $bank, array $extra = []): array
    {
        return $extra + ['party_type' => 'customer', 'client_id' => $client->id, 'payer_name' => $client->name, 'bank_account_id' => $bank->id, 'date' => now()->toDateString(), 'amount' => 500, 'method' => 'bank_transfer'];
    }

    public function test_a_deposit_credits_the_client_receivable_not_other_income(): void
    {
        [, $owner, $client, $bank] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($client, $bank, ['is_customer_deposit' => '1']))->assertSessionHasNoErrors();

        $voucher = ReceiptVoucher::firstOrFail();
        $this->assertTrue($voucher->is_customer_deposit);
        $entry = JournalEntry::where('source_type', 'receipt_voucher')->firstOrFail();
        $this->assertSame($client->fresh()->glAccount()->id, $entry->lines->firstWhere('credit', '>', 0)->account_id);
        $this->assertSame(500.0, $client->fresh()->customerDepositsTotal());
    }

    public function test_without_the_flag_it_still_books_to_other_income(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($client, $bank))->assertSessionHasNoErrors();

        $entry = JournalEntry::where('source_type', 'receipt_voucher')->firstOrFail();
        $this->assertNotSame($client->fresh()->glAccount()->id, $entry->lines->firstWhere('credit', '>', 0)->account_id);
    }

    public function test_deposit_needs_a_customer_and_cannot_be_combined_with_other_links(): void
    {
        [, $owner, $client, $bank] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($client, $bank, ['is_customer_deposit' => '1', 'party_type' => 'supplier', 'client_id' => null, 'supplier_id' => 1]))->assertSessionHasErrors();
        $this->post(route('app.receipt-vouchers.store'), $this->payload($client, $bank, ['is_customer_deposit' => '1', 'settles_opening_balance' => '1']))->assertSessionHasErrors('is_customer_deposit');
        $this->assertSame(0, ReceiptVoucher::count());
    }

    public function test_deposit_shows_on_the_statement_and_reduces_credit_exposure_and_aging(): void
    {
        [, $owner, $client, $bank] = $this->setUpAll();
        $client->update(['initial_balance' => 800, 'credit_limit' => 1000]);
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($client, $bank, ['is_customer_deposit' => '1', 'amount' => 300]));

        $this->assertSame(500.0, $client->fresh()->receivableExposure());
        $this->get(route('app.client-statements.show', $client))->assertOk()->assertSee('Customer deposit');
        $this->get(route('app.reports.aging', ['type' => 'receivable']))->assertOk();
    }

    private function sentInvoice(Company $company, Client $client, float $price): Invoice
    {
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-D-'.uniqid(), 'type' => 'standard', 'status' => 'sent', 'issue_date' => now(), 'due_date' => now()->addDays(30), 'currency' => 'SAR', 'exchange_rate' => 1, 'amount_paid' => 0]);
        $line = new InvoiceItem(['invoice_id' => $invoice->id, 'description' => 'Work', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 0, 'sort_order' => 0]);
        $line->recalculate();
        $line->save();
        $invoice->recalculateTotals();

        return $invoice->fresh();
    }

    public function test_applying_a_deposit_settles_the_invoice_without_new_journals_and_can_be_removed(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($client, $bank, ['is_customer_deposit' => '1', 'amount' => 600]));
        $voucher = ReceiptVoucher::firstOrFail();
        $invoice = $this->sentInvoice($company, $client, 1000);
        $journalsBefore = JournalEntry::count();

        $this->post(route('app.invoices.deposits.store', $invoice), ['receipt_voucher_id' => $voucher->id, 'amount' => 400])->assertSessionHasNoErrors();

        $this->assertSame(600.0, $invoice->fresh()->balanceDue());
        $this->assertSame('partially_paid', $invoice->fresh()->status);
        $this->assertSame(200.0, $voucher->fresh()->depositRemaining());
        $this->assertSame(200.0, $client->fresh()->customerDepositsTotal());
        $this->assertSame($journalsBefore, JournalEntry::count());

        $this->post(route('app.invoices.deposits.store', $invoice), ['receipt_voucher_id' => $voucher->id, 'amount' => 300])->assertSessionHasErrors('deposit');

        $this->post(route('app.invoices.deposits.store', $invoice), ['receipt_voucher_id' => $voucher->id, 'amount' => 200])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $client->fresh()->customerDepositsTotal());

        $application = \App\Models\CustomerDepositApplication::first();
        $this->delete(route('app.invoices.deposits.destroy', [$invoice, $application]))->assertSessionHasNoErrors();
        $this->assertSame(800.0, $invoice->fresh()->balanceDue()); // the 400 application was the first row, so 600 - 200 returns to 800
    }

    public function test_full_application_marks_paid_and_a_used_deposit_cannot_be_voided(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($client, $bank, ['is_customer_deposit' => '1', 'amount' => 1000]));
        $voucher = ReceiptVoucher::firstOrFail();
        $invoice = $this->sentInvoice($company, $client, 1000);

        $this->post(route('app.invoices.deposits.store', $invoice), ['receipt_voucher_id' => $voucher->id, 'amount' => 1000])->assertSessionHasNoErrors();
        $this->assertSame('paid', $invoice->fresh()->status);

        $this->post(route('app.receipt-vouchers.void', $voucher));
        $this->assertSame('issued', $voucher->fresh()->status);
        $this->get(route('app.invoices.show', $invoice))->assertOk()->assertSee('Customer deposits');
    }

    public function test_another_clients_deposit_cannot_be_used(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $other = Client::create(['company_id' => $company->id, 'name' => 'Other']);
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($other, $bank, ['is_customer_deposit' => '1', 'amount' => 500]));
        $invoice = $this->sentInvoice($company, $client, 1000);

        $this->post(route('app.invoices.deposits.store', $invoice), ['receipt_voucher_id' => ReceiptVoucher::firstOrFail()->id, 'amount' => 100])->assertSessionHasErrors('deposit');
    }
}
