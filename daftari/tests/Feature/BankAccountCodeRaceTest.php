<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Account::nextAvailableCode()'s free-slot scan (the 1001-1099 cash /
 * 1101-1149 bank reserved ranges) is a plain query with no lock of its
 * own, called from BankAccount::glAccount() the first time a bank/cash
 * account needs its dedicated ledger line — the exact same unguarded-race
 * shape already fixed for Account::nextSubAccountCode() (see
 * PartySubAccountCodeRaceTest). Two bank accounts added at nearly the
 * same instant could both compute the same next free code and race to
 * INSERT it; accounts' own unique(company_id, code) index stops silent
 * duplication, but the loser got a raw QueryException instead of simply
 * receiving the next free code after the winner's. glAccount() now locks
 * the company row (lockForUpdate()) for the duration — there's no single
 * parent account to lock the way the AR/AP sub-account fix does, since
 * this reserved range spans two system parents (1000 Cash, 1100 Bank).
 *
 * SQLite (used in this test suite) compiles lockForUpdate() to a no-op,
 * same limitation as DocumentNumberingRaceTest/PartySubAccountCodeRaceTest
 * already live with — what's verified here is that the transaction
 * wrapping doesn't change the normal, non-racing outcome.
 */
class BankAccountCodeRaceTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Bank Code Co.', 'slug' => 'bank-code-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    public function test_two_bank_accounts_get_distinct_codes_in_the_reserved_bank_range(): void
    {
        $company = $this->makeCompany();
        $bankA = BankAccount::create(['company_id' => $company->id, 'name' => 'Bank A', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bankB = BankAccount::create(['company_id' => $company->id, 'name' => 'Bank B', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $accountA = $bankA->glAccount();
        $accountB = $bankB->glAccount();

        $this->assertNotSame($accountA->code, $accountB->code);
        $this->assertSame('1101', $accountA->code);
        $this->assertSame('1102', $accountB->code);
    }

    public function test_two_cash_accounts_get_distinct_codes_in_the_reserved_cash_range(): void
    {
        $company = $this->makeCompany();
        $cashA = BankAccount::create(['company_id' => $company->id, 'name' => 'Petty Cash A', 'type' => 'cash', 'currency' => 'SAR', 'is_active' => true]);
        $cashB = BankAccount::create(['company_id' => $company->id, 'name' => 'Petty Cash B', 'type' => 'cash', 'currency' => 'SAR', 'is_active' => true]);

        $accountA = $cashA->glAccount();
        $accountB = $cashB->glAccount();

        $this->assertNotSame($accountA->code, $accountB->code);
        $this->assertSame('1001', $accountA->code);
        $this->assertSame('1002', $accountB->code);
    }

    public function test_calling_gl_account_twice_on_the_same_bank_account_never_creates_a_second_account(): void
    {
        $company = $this->makeCompany();
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $first = $bank->glAccount();
        $second = $bank->glAccount();

        $this->assertSame($first->id, $second->id);
        $bankParent = AccountMapping::resolve($company->id, 'DEFAULT_BANK');
        $this->assertSame(1, Account::where('company_id', $company->id)->where('parent_account_id', $bankParent->id)->count());
    }
}
