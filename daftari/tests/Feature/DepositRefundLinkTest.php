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
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Services\Accounting\LedgerPostingService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepositRefundLinkTest extends TestCase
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

    private function sentInvoice(Company $company, Client $client, float $price): Invoice
    {
        $invoice = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-D-'.uniqid(), 'type' => 'standard', 'status' => 'sent', 'issue_date' => now(), 'due_date' => now()->addDays(30), 'currency' => 'SAR', 'exchange_rate' => 1, 'amount_paid' => 0]);
        $line = new InvoiceItem(['invoice_id' => $invoice->id, 'description' => 'Work', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 0, 'sort_order' => 0]);
        $line->recalculate();
        $line->save();
        $invoice->recalculateTotals();

        return $invoice->fresh();
    }

    private function deposit(User $owner, Client $client, BankAccount $bank, float $amount): ReceiptVoucher
    {
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($client, $bank, ['is_customer_deposit' => '1', 'amount' => $amount]))->assertSessionHasNoErrors();

        return ReceiptVoucher::where('is_customer_deposit', true)->latest('id')->firstOrFail();
    }

    private function refund(User $owner, Client $client, BankAccount $bank, float $amount, ?ReceiptVoucher $deposit = null)
    {
        return $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payee_name' => $client->name,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'is_customer_refund' => '1',
            'refunded_deposit_id' => $deposit?->id,
        ]);
    }

    private function applyDeposit(Invoice $invoice, ReceiptVoucher $deposit, float $amount)
    {
        return $this->post(route('app.invoices.deposits.store', $invoice), ['receipt_voucher_id' => $deposit->id, 'amount' => $amount]);
    }

    public function test_a_refunded_deposit_can_no_longer_be_applied_to_an_invoice(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $deposit = $this->deposit($owner, $client, $bank, 600);
        $this->refund($owner, $client, $bank, 600, $deposit)->assertSessionHasNoErrors();
        $invoice = $this->sentInvoice($company, $client, 1000);
        app(LedgerPostingService::class)->postInvoiceIssued($invoice->fresh());

        $this->applyDeposit($invoice, $deposit, 600)->assertSessionHasErrors('deposit');

        $this->assertEqualsWithDelta(0.0, $deposit->fresh()->depositRemaining(), 0.001);
        $this->assertEqualsWithDelta(1000.0, $invoice->fresh()->balanceDue(), 0.001);   // the same 1000 the ledger says the customer owes
    }

    public function test_a_deposit_has_to_be_named_to_be_refunded(): void
    {
        [, $owner, $client, $bank] = $this->setUpAll();
        $this->deposit($owner, $client, $bank, 600);

        $this->refund($owner, $client, $bank, 600)->assertSessionHasErrors('amount');

        $this->assertSame(0, PaymentVoucher::count());
    }

    public function test_a_deposit_refund_cannot_exceed_what_is_still_unapplied_on_it(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $deposit = $this->deposit($owner, $client, $bank, 600);
        $invoice = $this->sentInvoice($company, $client, 1000);
        $this->applyDeposit($invoice, $deposit, 100)->assertSessionHasNoErrors();

        $this->refund($owner, $client, $bank, 501, $deposit)->assertSessionHasErrors('amount');
        $this->refund($owner, $client, $bank, 500, $deposit)->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(0.0, $deposit->fresh()->depositRemaining(), 0.001);
    }

    public function test_part_refunding_leaves_the_rest_to_apply(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $deposit = $this->deposit($owner, $client, $bank, 600);
        $this->refund($owner, $client, $bank, 200, $deposit)->assertSessionHasNoErrors();
        $invoice = $this->sentInvoice($company, $client, 1000);

        $this->applyDeposit($invoice, $deposit, 401)->assertSessionHasErrors('deposit');
        $this->applyDeposit($invoice, $deposit, 400)->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(600.0, $invoice->fresh()->balanceDue(), 0.001);
    }

    public function test_another_customers_deposit_cannot_be_named(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $other = Client::create(['company_id' => $company->id, 'name' => 'Other']);
        $theirs = $this->deposit($owner, $other, $bank, 600);

        $this->refund($owner, $client, $bank, 100, $theirs)->assertSessionHasErrors('refunded_deposit_id');

        $this->assertSame(0, PaymentVoucher::count());
    }

    public function test_voiding_the_refund_gives_the_deposit_back(): void
    {
        [, $owner, $client, $bank] = $this->setUpAll();
        $deposit = $this->deposit($owner, $client, $bank, 600);
        $this->refund($owner, $client, $bank, 600, $deposit);
        $refund = PaymentVoucher::firstOrFail();
        $this->assertEqualsWithDelta(0.0, $deposit->fresh()->depositRemaining(), 0.001);

        $this->actingAs($owner)->post(route('app.payment-vouchers.void', $refund))->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(600.0, $deposit->fresh()->depositRemaining(), 0.001);
        $this->assertEqualsWithDelta(600.0, $client->fresh()->customerDepositsTotal(), 0.001);
    }

    public function test_a_refunded_deposit_cannot_be_voided_or_lowered(): void
    {
        [, $owner, $client, $bank] = $this->setUpAll();
        $deposit = $this->deposit($owner, $client, $bank, 600);
        $this->refund($owner, $client, $bank, 400, $deposit)->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('app.receipt-vouchers.void', $deposit));
        $this->assertSame('issued', $deposit->fresh()->status);

        $this->put(route('app.receipt-vouchers.update', $deposit), $this->payload($client, $bank, ['is_customer_deposit' => '1', 'amount' => 300]))->assertSessionHasErrors('amount');
        $this->assertEqualsWithDelta(600.0, (float) $deposit->fresh()->amount, 0.001);
    }

    public function test_a_deposit_refund_waiting_for_approval_already_holds_its_share(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $company->update(['payment_voucher_approval_threshold' => 100]);
        $deposit = $this->deposit($owner->fresh(), $client, $bank, 600);

        $this->refund($owner->fresh(), $client, $bank, 400, $deposit)->assertSessionHasNoErrors();
        $this->assertSame('pending_approval', PaymentVoucher::firstOrFail()->status);

        $this->refund($owner->fresh(), $client, $bank, 300, $deposit)->assertSessionHasErrors('amount');   // only 200 left
        $this->assertEqualsWithDelta(200.0, $deposit->fresh()->depositRemaining(), 0.001);
    }

    public function test_deposits_and_other_credit_are_refunded_from_separate_pools(): void
    {
        [$company, $owner, $client, $bank] = $this->setUpAll();
        $deposit = $this->deposit($owner, $client, $bank, 600);
        // 200 of credit that is not a deposit (an overpayment, say).
        app(LedgerPostingService::class)->post($company, 'test_credit', $client->id, 'Credit', now(), [
            ['account_id' => $bank->glAccount()->id, 'debit' => 200],
            ['account_id' => $client->fresh()->glAccount()->id, 'credit' => 200],
        ]);

        $this->refund($owner, $client, $bank, 201)->assertSessionHasErrors('amount');
        $this->refund($owner, $client, $bank, 200)->assertSessionHasNoErrors();
        $this->refund($owner, $client, $bank, 1)->assertSessionHasErrors('amount');
        $this->refund($owner, $client, $bank, 600, $deposit)->assertSessionHasNoErrors();
    }

    public function test_editing_a_deposit_refund_keeps_its_link_and_checks_the_new_amount(): void
    {
        [, $owner, $client, $bank] = $this->setUpAll();
        $deposit = $this->deposit($owner, $client, $bank, 600);
        $this->refund($owner, $client, $bank, 300, $deposit)->assertSessionHasNoErrors();
        $refund = PaymentVoucher::firstOrFail();

        $edit = fn (float $amount) => $this->actingAs($owner)->put(route('app.payment-vouchers.update', $refund), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payee_name' => $client->name,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'refunded_deposit_id' => $deposit->id,
        ]);

        $edit(700)->assertSessionHasErrors('amount');
        $edit(600)->assertSessionHasNoErrors();

        $this->assertSame($deposit->id, $refund->fresh()->refunded_deposit_id);
        $this->assertEqualsWithDelta(0.0, $deposit->fresh()->depositRemaining(), 0.001);
    }

    public function test_the_refund_form_offers_the_customers_open_deposits_on_create_and_edit(): void
    {
        [, $owner, $client, $bank] = $this->setUpAll();
        $deposit = $this->deposit($owner, $client, $bank, 600);

        $this->actingAs($owner)->get(route('app.payment-vouchers.create'))->assertOk()
            ->assertSee('refunded_deposit_id')->assertSee($deposit->voucher_number)->assertSee('600.00');

        $this->refund($owner, $client, $bank, 600, $deposit)->assertSessionHasNoErrors();
        $refund = PaymentVoucher::firstOrFail();

        // The fully refunded deposit is no longer offered for a new refund, but the voucher being edited keeps it.
        $this->get(route('app.payment-vouchers.create'))->assertOk()->assertDontSee($deposit->voucher_number);
        $this->get(route('app.payment-vouchers.edit', $refund))->assertOk()->assertSee($deposit->voucher_number);
    }
}
