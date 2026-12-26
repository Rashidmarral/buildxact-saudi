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
use App\Models\AdvanceCredit;
use App\Models\PrepaymentInvoice;
use App\Models\ReceiptVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CancelInvoiceWithApplicationsTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'CD Co.', 'slug' => 'cd-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'zatca_integration_mode' => 'disabled']);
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

    private function sentInvoice(Company $company, Client $client, float $price): Invoice
    {
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-D-'.uniqid(), 'type' => 'standard', 'status' => 'draft', 'issue_date' => now(), 'due_date' => now()->addDays(30), 'currency' => 'SAR', 'exchange_rate' => 1, 'amount_paid' => 0]);
        $line = new InvoiceItem(['invoice_id' => $invoice->id, 'description' => 'Work', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 0, 'sort_order' => 0]);
        $line->recalculate();
        $line->save();
        $invoice->recalculateTotals();

        return $invoice->fresh();
    }


    /** A real issued invoice: posted to the ledger through the app's own send action. */
    private function issued(Company $company, User $owner, Client $client, float $price): Invoice
    {
        $invoice = $this->sentInvoice($company, $client, $price);
        $this->actingAs($owner)->post(route('app.invoices.send', $invoice))->assertSessionHasNoErrors();

        return $invoice->fresh();
    }

    private function cancel(User $owner, Invoice $invoice)
    {
        return $this->actingAs($owner)->post(route('app.invoices.cancel', $invoice), ['reason' => 'test']);
    }

    public function test_an_invoice_with_a_deposit_applied_cannot_be_cancelled_until_it_is_removed(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($client, $bank, ['is_customer_deposit' => '1', 'amount' => 600]))->assertSessionHasNoErrors();
        $voucher = ReceiptVoucher::firstOrFail();
        $invoice = $this->issued($company, $owner, $client, 400);
        $this->post(route('app.invoices.deposits.store', $invoice), ['receipt_voucher_id' => $voucher->id, 'amount' => 400])->assertSessionHasNoErrors();
        $entries = JournalEntry::count();

        $this->cancel($owner, $invoice)->assertSessionHasErrors('invoice');

        $this->assertNotSame('cancelled', $invoice->fresh()->status);
        $this->assertSame($entries, JournalEntry::count(), 'nothing was reversed');
        $this->assertSame(200.0, $voucher->fresh()->depositRemaining());

        // Removing the application returns the amount to the deposit, and then the cancel goes through.
        $application = \App\Models\CustomerDepositApplication::firstOrFail();
        $this->delete(route('app.invoices.deposits.destroy', [$invoice, $application]))->assertSessionHasNoErrors();
        $this->assertSame(600.0, $voucher->fresh()->depositRemaining());

        $this->cancel($owner, $invoice)->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertSame(600.0, $voucher->fresh()->depositRemaining(), 'the deposit and the ledger now agree');
    }

    public function test_an_invoice_with_an_advance_credit_applied_cannot_be_cancelled_until_it_is_removed(): void
    {
        [$company, $owner, $client] = $this->setUpAll();
        $credit = AdvanceCredit::create(['company_id' => $company->id, 'client_id' => $client->id, 'name' => 'Advance']);
        $portion = $credit->portions()->create(['company_id' => $company->id, 'description' => 'Advance', 'amount' => 300, 'vat_rate' => 0, 'vat_amount' => 0, 'total' => 300]);
        $invoice = $this->issued($company, $owner, $client, 400);
        $this->post(route('app.advance-credits.apply', $invoice), ['advance_credit_portion_id' => $portion->id, 'amount' => 300])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $portion->fresh()->remainingTotal());

        $this->cancel($owner, $invoice)->assertSessionHasErrors('invoice');
        $this->assertNotSame('cancelled', $invoice->fresh()->status);

        $application = \App\Models\AdvanceCreditApplication::firstOrFail();
        $this->delete(route('app.advance-credits.unapply', [$invoice, $application]))->assertSessionHasNoErrors();
        $this->cancel($owner, $invoice)->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertSame(300.0, $portion->fresh()->remainingTotal());
    }

    public function test_an_invoice_with_a_prepayment_invoice_applied_cannot_be_cancelled_until_it_is_removed(): void
    {
        [$company, $owner, $client] = $this->setUpAll();
        $prepayment = PrepaymentInvoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'prepayment_number' => 'PRE-1', 'type' => 'standard', 'status' => 'issued',
            'issue_date' => now()->toDateString(), 'amount' => 200, 'vat_rate' => 0, 'vat_amount' => 0, 'total' => 200, 'currency' => 'SAR',
        ]);
        $invoice = $this->issued($company, $owner, $client, 400);
        $this->post(route('app.prepayment-invoices.apply', $invoice), ['prepayment_invoice_id' => $prepayment->id, 'amount' => 200])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $prepayment->fresh()->remainingTotal());

        $this->cancel($owner, $invoice)->assertSessionHasErrors('invoice');
        $this->assertNotSame('cancelled', $invoice->fresh()->status);

        $application = \App\Models\PrepaymentInvoiceApplication::firstOrFail();
        $this->delete(route('app.prepayment-invoices.unapply', [$invoice, $application]))->assertSessionHasNoErrors();
        $this->cancel($owner, $invoice)->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $invoice->fresh()->status);
        $this->assertSame(200.0, $prepayment->fresh()->remainingTotal());
    }

    public function test_an_invoice_with_no_applications_still_cancels_normally(): void
    {
        [$company, $owner, $client] = $this->setUpAll();
        $invoice = $this->issued($company, $owner, $client, 400);

        $this->cancel($owner, $invoice)->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $invoice->fresh()->status);
    }
}
