<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "i have create some manual entries in journal but there is no
 * transaction or balance shows in bank accounts sidebar menu" —
 * BankAccount::currentBalance() used to hand-sum one whitelisted
 * transaction type at a time (receipt vouchers, invoice payments,
 * incomes, payment vouchers, expenses, bank transfers) instead of
 * summing this account's own dedicated ledger line — so it never
 * counted a manual journal entry, nor several other transaction types
 * that already correctly post to that ledger line (a bill payment, a
 * payroll run settlement, a card/POS settlement, a GL opening balance
 * transfer). Fixed by summing the ledger line itself.
 */
class BankAccountBalanceReflectsAllGlActivityTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'GL Balance Co.', 'slug' => 'gl-balance-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_a_manual_journal_entry_posted_to_a_bank_accounts_own_ledger_line_now_counts_toward_its_balance(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $this->actingAs($owner)->post(route('app.bank-accounts.store'), [
            'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'opening_balance' => 1000,
        ])->assertSessionDoesntHaveErrors();
        $bankAccount = BankAccount::where('company_id', $company->id)->where('name', 'SNB Operating')->firstOrFail();

        $this->assertSame(1000.0, $bankAccount->currentBalance(), 'sanity check: opening balance alone before any posting');

        // A capital injection: debit the bank, credit Owner's Equity —
        // exactly the kind of manual entry the report described, posted
        // to this specific bank account (not the generic shared
        // Bank/Cash parent), via the real manual-journal-entry form.
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        $dedicatedBankAccount = $bankAccount->glAccount();

        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => now()->toDateString(),
            'description' => 'Owner capital injection',
            'lines' => [
                ['account_id' => $dedicatedBankAccount->id, 'debit' => 50000, 'credit' => 0],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 50000],
            ],
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame(51000.0, $bankAccount->fresh()->currentBalance(), 'the manual entry must now be reflected, not silently ignored');
    }

    public function test_a_bank_account_with_no_ledger_line_yet_shows_just_its_opening_balance(): void
    {
        // Bypasses the controller (which eagerly creates the dedicated
        // ledger line at creation time) to simulate a row from before
        // this per-bank-account ledger feature existed, or any other
        // state where account_id genuinely has no value yet.
        $company = $this->makeCompany();
        $bankAccount = BankAccount::create([
            'company_id' => $company->id, 'name' => 'Untouched Account', 'type' => 'bank', 'opening_balance' => 2500,
        ]);

        $this->assertNull($bankAccount->account_id);
        $this->assertSame(2500.0, $bankAccount->currentBalance());
        $this->assertNull($bankAccount->fresh()->account_id, 'reading the balance must never have the side effect of creating a ledger line');
    }
}
