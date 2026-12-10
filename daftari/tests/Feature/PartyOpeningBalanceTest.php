<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A customer's/supplier's carried-forward "Initial balance" used to feed
 * only the client statement/portal; it now also posts to the ledger
 * (party sub-account vs Owner's Equity) and shows in the aging reports.
 */
class PartyOpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Party OB Co.', 'slug' => 'pob-'.uniqid(), 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function clientPayload(array $extra = []): array
    {
        return array_merge(['client_code' => 'C-'.uniqid(), 'type' => 'company', 'name' => 'Opening Client'], $extra);
    }

    public function test_a_client_opening_balance_debits_its_receivable_and_credits_equity(): void
    {
        [$company, $owner] = $this->setUpCompany();

        $this->actingAs($owner)->post(route('app.clients.store'), $this->clientPayload(['initial_balance' => 1500, 'initial_balance_date' => '2026-01-01']))->assertSessionDoesntHaveErrors();

        $client = Client::where('name', 'Opening Client')->firstOrFail();
        $entry = JournalEntry::where('source_type', 'client_opening_balance')->where('source_id', $client->id)->firstOrFail();
        $this->assertSame('2026-01-01', $entry->entry_date->toDateString());
        $this->assertSame(1500.0, $entry->totalDebit());
        $debit = $entry->lines->firstWhere('debit', '>', 0);
        $this->assertSame($client->fresh()->account_id, $debit->account_id);
        $this->assertSame('3000', Account::find($entry->lines->firstWhere('credit', '>', 0)->account_id)->code);
    }

    public function test_editing_the_balance_replaces_the_posting_and_zero_removes_it(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $client = Client::create(['company_id' => $company->id, 'type' => 'company', 'name' => 'Edit Client']);

        $update = fn (array $extra) => $this->actingAs($owner)->put(route('app.clients.update', $client), ['client_code' => 'CE-1', 'type' => 'company', 'name' => 'Edit Client'] + $extra)->assertSessionDoesntHaveErrors();

        $update(['initial_balance' => 100, 'initial_balance_date' => '2026-02-01']);
        $update(['initial_balance' => 100, 'initial_balance_date' => '2026-02-01']); // unchanged → no duplicate
        $update(['initial_balance' => 250, 'initial_balance_date' => '2026-02-01']);

        $entries = JournalEntry::where('source_type', 'client_opening_balance')->where('source_id', $client->id)->get();
        $this->assertCount(1, $entries);
        $this->assertSame(250.0, $entries->first()->totalDebit());

        $update(['initial_balance' => 0]);
        $this->assertSame(0, JournalEntry::where('source_type', 'client_opening_balance')->where('source_id', $client->id)->count());
    }

    public function test_a_supplier_opening_balance_credits_its_payable(): void
    {
        [$company, $owner] = $this->setUpCompany();

        $this->actingAs($owner)->post(route('app.suppliers.store'), ['type' => 'company', 'name' => 'Opening Supplier', 'initial_balance' => 800, 'initial_balance_date' => '2026-01-01'])->assertSessionDoesntHaveErrors();

        $supplier = Supplier::where('name', 'Opening Supplier')->firstOrFail();
        $entry = JournalEntry::where('source_type', 'supplier_opening_balance')->where('source_id', $supplier->id)->firstOrFail();
        $credit = $entry->lines->firstWhere('credit', '>', 0);
        $this->assertSame($supplier->fresh()->account_id, $credit->account_id);
        $this->assertSame(800.0, $entry->totalDebit());
    }

    public function test_a_locked_period_blocks_a_new_opening_balance(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $company->update(['accounting_lock_date' => '2026-06-30']);

        $this->actingAs($owner)->post(route('app.clients.store'), $this->clientPayload(['initial_balance' => 500, 'initial_balance_date' => '2026-01-01']))->assertSessionHasErrors('initial_balance');
        $this->assertSame(0, Client::where('name', 'Opening Client')->count(), 'The client must not be saved half-way.');
    }

    public function test_opening_balances_appear_in_the_aging_reports(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $this->actingAs($owner)->post(route('app.clients.store'), $this->clientPayload(['initial_balance' => 1500, 'initial_balance_date' => now()->subDays(45)->toDateString()]));
        $this->actingAs($owner)->post(route('app.suppliers.store'), ['type' => 'company', 'name' => 'Opening Supplier', 'initial_balance' => 800, 'initial_balance_date' => now()->subDays(100)->toDateString()]);

        $this->actingAs($owner)->get(route('app.reports.aging', ['type' => 'receivables']))->assertOk()->assertSee('Opening Client')->assertSee('1,500.00');
        $this->actingAs($owner)->get(route('app.reports.aging', ['type' => 'payables']))->assertOk()->assertSee('Opening Supplier')->assertSee('800.00');
    }

    private function bank(Company $company): \App\Models\BankAccount
    {
        return \App\Models\BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'bank_name' => 'Al Rajhi Bank', 'type' => 'bank', 'is_active' => true]);
    }

    public function test_a_receipt_voucher_settles_a_customers_opening_balance(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $this->actingAs($owner)->post(route('app.clients.store'), $this->clientPayload(['initial_balance' => 1500, 'initial_balance_date' => now()->subDays(45)->toDateString()]));
        $client = Client::where('name', 'Opening Client')->firstOrFail();
        $bank = $this->bank($company);

        $voucher = fn (float $amount, array $extra = []) => $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $extra + [
            'party_type' => 'customer', 'client_id' => $client->id, 'payer_name' => 'Opening Client', 'bank_account_id' => $bank->id,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'settles_opening_balance' => 1,
        ]);

        $voucher(600)->assertSessionDoesntHaveErrors();
        $rv = \App\Models\ReceiptVoucher::firstOrFail();
        $this->assertTrue($rv->settles_opening_balance);

        $entry = JournalEntry::where('source_type', 'receipt_voucher')->where('source_id', $rv->id)->with('lines')->firstOrFail();
        $this->assertSame($client->fresh()->account_id, $entry->lines->firstWhere('credit', '>', 0)->account_id, 'credits the customer\'s own AR account, not Other Income');
        $this->assertSame(900.0, $client->fresh()->openingBalanceOutstanding());

        $voucher(1000)->assertSessionHasErrors('settles_opening_balance'); // more than the 900 still owed
        $voucher(100, ['counter_account_id' => Account::where('company_id', $company->id)->where('code', '4200')->first()->id])->assertSessionHasErrors('settles_opening_balance');

        $this->actingAs($owner)->get(route('app.reports.aging', ['type' => 'receivables']))->assertSee('900.00')->assertDontSee('1,500.00');
    }

    public function test_a_payment_voucher_settles_a_suppliers_opening_balance(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $this->actingAs($owner)->post(route('app.suppliers.store'), ['type' => 'company', 'name' => 'Opening Supplier', 'initial_balance' => 800, 'initial_balance_date' => now()->subDays(60)->toDateString()]);
        $supplier = Supplier::where('name', 'Opening Supplier')->firstOrFail();
        $bank = $this->bank($company);

        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => 'Opening Supplier', 'bank_account_id' => $bank->id,
            'date' => now()->toDateString(), 'amount' => 300, 'method' => 'cash', 'settles_opening_balance' => 1,
        ])->assertSessionDoesntHaveErrors();

        $pv = \App\Models\PaymentVoucher::firstOrFail();
        $entry = JournalEntry::where('source_type', 'payment_voucher')->where('source_id', $pv->id)->with('lines')->firstOrFail();
        $this->assertSame($supplier->fresh()->account_id, $entry->lines->firstWhere('debit', '>', 0)->account_id, 'debits the supplier\'s own AP account');
        $this->assertSame(500.0, $supplier->fresh()->openingBalanceOutstanding());
    }
}
