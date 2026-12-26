<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetentionReleaseTest extends TestCase
{
    use RefreshDatabase;

    private function setupInvoice(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Contractor client']);
        // 1,000 + 15% VAT = 1,150; 10% of the subtotal (100) is held back.
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-R1', 'issue_date' => now(), 'due_date' => now(), 'status' => 'sent', 'currency' => 'SAR', 'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150, 'discount_type' => 'fixed', 'discount_value' => 0, 'retention_rate' => 10, 'retention_amount' => 100]);
        app(LedgerPostingService::class)->postInvoiceIssued($invoice);

        return [$company, $owner, $client, $invoice];
    }

    private function balance(Company $company, string $key, ?Client $client = null): float
    {
        // Each customer has its own receivable sub-account named after it.
        $account = $key === 'AR' ? Account::where('company_id', $company->id)->where('name', $client->name)->firstOrFail() : AccountMapping::resolve($company->id, $key);

        return round((float) JournalEntryLine::where('account_id', $account->id)->sum('debit') - (float) JournalEntryLine::where('account_id', $account->id)->sum('credit'), 2);
    }

    private function pay(Invoice $invoice, float $amount): InvoicePayment
    {
        $payment = $invoice->invoicePayments()->create(['amount' => $amount, 'paid_at' => now(), 'method' => 'bank']);
        $invoice->amount_paid = $invoice->invoicePayments()->sum('amount');
        $invoice->status = $invoice->isFullyPaid() ? 'paid' : 'partially_paid';
        $invoice->save();
        app(LedgerPostingService::class)->postInvoicePayment($payment->fresh(['invoice']));

        return $payment;
    }

    public function test_paying_the_ordinary_part_leaves_retention_open_and_paying_the_rest_releases_it(): void
    {
        [$company, , $client, $invoice] = $this->setupInvoice();
        $this->assertSame(1050.0, $this->balance($company, 'AR', $client));
        $this->assertSame(100.0, $this->balance($company, 'AR_RETENTION'));

        $this->pay($invoice, 1050);
        $this->assertSame(0.0, $this->balance($company, 'AR', $client), 'ordinary receivables are cleared, not driven negative');
        $this->assertSame(100.0, $this->balance($company, 'AR_RETENTION'), 'retention is still owed');

        $this->pay($invoice->fresh(), 100);
        $this->assertSame(0.0, $this->balance($company, 'AR', $client));
        $this->assertSame(0.0, $this->balance($company, 'AR_RETENTION'), 'releasing the retention clears it');
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_one_payment_for_everything_clears_both_accounts_and_an_invoice_without_retention_is_unchanged(): void
    {
        [$company, , $client, $invoice] = $this->setupInvoice();
        $this->pay($invoice, 1150);
        $this->assertSame(0.0, $this->balance($company, 'AR', $client));
        $this->assertSame(0.0, $this->balance($company, 'AR_RETENTION'));

        $plain = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-R2', 'issue_date' => now(), 'due_date' => now(), 'status' => 'sent', 'currency' => 'SAR', 'subtotal' => 200, 'vat_total' => 30, 'total' => 230, 'discount_type' => 'fixed', 'discount_value' => 0]);
        app(LedgerPostingService::class)->postInvoiceIssued($plain);
        $this->pay($plain, 230);
        $this->assertSame(0.0, $this->balance($company, 'AR', $client));
        $this->assertSame(0.0, $this->balance($company, 'AR_RETENTION'));
    }

    public function test_receipt_voucher_releasing_retention_credits_the_retention_account(): void
    {
        [$company, $owner, $client, $invoice] = $this->setupInvoice();
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $receive = fn (float $amount) => $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'invoice_id' => $invoice->id,
            'date' => now()->toDateString(), 'payer_name' => 'Contractor client', 'amount' => $amount, 'method' => 'bank_transfer',
        ])->assertSessionDoesntHaveErrors();

        $receive(1050);
        $this->assertSame(0.0, $this->balance($company, 'AR', $client));
        $this->assertSame(100.0, $this->balance($company, 'AR_RETENTION'));

        $receive(100);
        $this->assertSame(0.0, $this->balance($company, 'AR', $client));
        $this->assertSame(0.0, $this->balance($company, 'AR_RETENTION'));
    }

    public function test_register_lists_unreleased_retention_and_drops_it_once_released(): void
    {
        [$company, $owner, $client, $invoice] = $this->setupInvoice();

        $this->assertSame(100.0, $invoice->retentionOutstanding());
        $this->actingAs($owner)->get(route('app.reports.retention'))->assertOk()->assertSee('INV-R1')->assertSee('Contractor client');
        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))->assertOk()->assertSee('Retention held');

        $this->pay($invoice, 1050);
        $this->assertSame(100.0, $invoice->fresh()->retentionOutstanding(), 'still held after the ordinary part is paid');

        $this->pay($invoice->fresh(), 100);
        $this->assertSame(0.0, $invoice->fresh()->retentionOutstanding());
        $this->actingAs($owner)->get(route('app.reports.retention'))->assertSee('No retention is being held');
    }
}
