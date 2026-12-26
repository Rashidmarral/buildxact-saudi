<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Account::nextSubAccountCode()'s "next" computation is a plain
 * MAX(code) with no lock of its own, called from Client::glAccount()/
 * Supplier::glAccount() the first time a party needs its dedicated AR/AP
 * sub-account. Two parties billed for the first time at nearly the same
 * instant could both compute the same next code and race to INSERT it —
 * accounts' own unique(company_id, code) index stops both from
 * succeeding, but without something serializing the two calls, the
 * loser got a raw QueryException instead of simply receiving the next
 * code after the winner's. glAccount() now locks the parent account row
 * (lockForUpdate(), same pattern as Company::nextSequenceNumber() —
 * see DocumentNumberingRaceTest for that one) for the duration of the
 * code computation + create, so concurrent calls queue up safely.
 *
 * SQLite (used in this test suite) compiles lockForUpdate() to a no-op,
 * so this can't reproduce the actual blocking a real concurrent request
 * gets on MySQL — exactly the same limitation DocumentNumberingRaceTest
 * already lives with for the equivalent sequence-number lock. What's
 * verified here is that the transaction wrapping doesn't change the
 * normal, non-racing outcome: distinct parties still get distinct,
 * correctly incrementing sub-account codes.
 */
class PartySubAccountCodeRaceTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Sub Account Co.', 'slug' => 'sub-account-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    public function test_two_clients_needing_a_sub_account_under_the_same_parent_get_distinct_codes(): void
    {
        $company = $this->makeCompany();
        $clientA = Client::create(['company_id' => $company->id, 'name' => 'Client A']);
        $clientB = Client::create(['company_id' => $company->id, 'name' => 'Client B']);

        $accountA = $clientA->glAccount();
        $accountB = $clientB->glAccount();

        $this->assertNotSame($accountA->code, $accountB->code);
        $ar = AccountMapping::resolve($company->id, 'ACCOUNTS_RECEIVABLE');
        $this->assertSame($ar->code.'-001', $accountA->code);
        $this->assertSame($ar->code.'-002', $accountB->code);
    }

    public function test_two_suppliers_needing_a_sub_account_under_the_same_parent_get_distinct_codes(): void
    {
        $company = $this->makeCompany();
        $supplierA = Supplier::create(['company_id' => $company->id, 'type' => 'company', 'name' => 'Supplier A']);
        $supplierB = Supplier::create(['company_id' => $company->id, 'type' => 'company', 'name' => 'Supplier B']);

        $accountA = $supplierA->glAccount();
        $accountB = $supplierB->glAccount();

        $this->assertNotSame($accountA->code, $accountB->code);
        $ap = AccountMapping::resolve($company->id, 'ACCOUNTS_PAYABLE');
        $this->assertSame($ap->code.'-001', $accountA->code);
        $this->assertSame($ap->code.'-002', $accountB->code);
    }

    public function test_calling_gl_account_twice_on_the_same_client_never_creates_a_second_account(): void
    {
        $company = $this->makeCompany();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Repeat Client']);

        $first = $client->glAccount();
        $second = $client->glAccount();

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Account::where('company_id', $company->id)->where('parent_account_id', AccountMapping::resolve($company->id, 'ACCOUNTS_RECEIVABLE')->id)->count());
    }
}
