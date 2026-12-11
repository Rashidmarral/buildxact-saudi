<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartyRefundTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'Ref Co.', 'slug' => 'ref-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Cli Co', 'client_code' => 'C1']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Sup Co', 'type' => 'company']);

        return [$company, $owner, $bank, $client, $supplier];
    }

    public function test_customer_refund_debits_the_customer_receivable_not_expense(): void
    {
        [$company, $owner, $bank, $client] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payee_name' => 'Cli Co',
            'date' => now()->toDateString(), 'amount' => '400', 'method' => 'bank_transfer', 'is_customer_refund' => '1',
        ])->assertSessionHasNoErrors();

        $entry = JournalEntry::where('source_type', 'payment_voucher')->firstOrFail();
        $debitAccounts = $entry->lines->where('debit', '>', 0)->pluck('account_id')->all();
        $this->assertSame([$client->fresh()->glAccount()->id], $debitAccounts);
        $this->assertTrue(PaymentVoucher::firstOrFail()->is_customer_refund);
    }

    public function test_customer_refund_must_be_to_a_customer_and_unlinked(): void
    {
        [$company, $owner, $bank, $client, $supplier] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => 'Sup Co',
            'date' => now()->toDateString(), 'amount' => '400', 'method' => 'cash', 'is_customer_refund' => '1',
        ])->assertSessionHasErrors('is_customer_refund');
        $this->assertSame(0, PaymentVoucher::count());
    }

    public function test_supplier_refund_credits_the_supplier_payable_not_income(): void
    {
        [$company, $owner, $bank, $client, $supplier] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payer_name' => 'Sup Co',
            'date' => now()->toDateString(), 'amount' => '250', 'method' => 'bank_transfer', 'is_supplier_refund' => '1',
        ])->assertSessionHasNoErrors();

        $entry = JournalEntry::where('source_type', 'receipt_voucher')->firstOrFail();
        $creditAccounts = $entry->lines->where('credit', '>', 0)->pluck('account_id')->all();
        $this->assertSame([$supplier->fresh()->glAccount()->id], $creditAccounts);
        $this->assertTrue(ReceiptVoucher::firstOrFail()->is_supplier_refund);
    }

    public function test_supplier_refund_rejected_for_a_customer(): void
    {
        [$company, $owner, $bank, $client] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payer_name' => 'Cli Co',
            'date' => now()->toDateString(), 'amount' => '250', 'method' => 'cash', 'is_supplier_refund' => '1',
        ])->assertSessionHasErrors('is_supplier_refund');
    }

    public function test_refunds_show_on_the_statements(): void
    {
        [$company, $owner, $bank, $client, $supplier] = $this->setUpAll();
        $this->actingAs($owner);
        $this->post(route('app.payment-vouchers.store'), ['bank_account_id' => $bank->id, 'party_type' => 'customer', 'client_id' => $client->id, 'payee_name' => 'Cli Co', 'date' => now()->toDateString(), 'amount' => '400', 'method' => 'cash', 'is_customer_refund' => '1']);
        $this->post(route('app.receipt-vouchers.store'), ['bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payer_name' => 'Sup Co', 'date' => now()->toDateString(), 'amount' => '250', 'method' => 'cash', 'is_supplier_refund' => '1']);

        $this->get(route('app.reports.account-statement', ['type' => 'supplier', 'supplier_id' => $supplier->id]))->assertOk()->assertSee('Refund received');
        $this->get(route('app.client-statements.show', $client))->assertOk()->assertSee('Refund paid');
    }
}
