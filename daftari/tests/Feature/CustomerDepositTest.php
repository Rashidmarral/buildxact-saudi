<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Client;
use App\Models\Company;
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
}
