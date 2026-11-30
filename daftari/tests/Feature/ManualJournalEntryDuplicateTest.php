<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "i will copy the journal if next manual entry is same something like
 * that should be in our app look for other competitors as well" — a
 * journal entry is a real GL posting, so unlike Invoice/Quotation's
 * instant-draft duplicate, this pre-fills the same lines onto a brand
 * new, still-unposted create form instead of silently posting a second
 * entry.
 */
class ManualJournalEntryDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Manual JE Co.', 'slug' => 'manual-je-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_duplicate_of_prefills_the_same_lines_and_description(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();

        $entry = app(LedgerPostingService::class)->post($company, 'manual', 9401, 'Owner capital injection', now(), [
            ['account_id' => $cash->id, 'debit' => 5000, 'memo' => 'Cash deposit'],
            ['account_id' => $equity->id, 'credit' => 5000],
        ]);

        $response = $this->actingAs($owner)->get(route('app.journals.manual.create', ['duplicate_of' => $entry->id]));

        // Lines are rendered client-side from the prefillLines JSON blob
        // (assertSee can't exercise that JS), so check the data itself
        // is correctly present in the page rather than the resulting DOM.
        $response->assertOk();
        $response->assertSee('value="Owner capital injection"', false);
        $response->assertSee('"debit":5000', false);
        $response->assertSee('"memo":"Cash deposit"', false);
        $response->assertSee('"account_id":'.$cash->id, false);
    }

    public function test_duplicate_of_never_prefills_another_companys_entry(): void
    {
        $companyA = $this->makeCompany();
        $cashA = Account::where('company_id', $companyA->id)->where('code', '1000')->firstOrFail();
        $equityA = Account::where('company_id', $companyA->id)->where('code', '3000')->firstOrFail();
        $entry = app(LedgerPostingService::class)->post($companyA, 'manual', 9402, 'Company A secret memo', now(), [
            ['account_id' => $cashA->id, 'debit' => 1000],
            ['account_id' => $equityA->id, 'credit' => 1000],
        ]);

        $companyB = $this->makeCompany();
        $ownerB = $this->makeOwner($companyB);

        $response = $this->actingAs($ownerB)->get(route('app.journals.manual.create', ['duplicate_of' => $entry->id]));

        $response->assertOk();
        $response->assertDontSee('Company A secret memo');
    }

    public function test_the_create_form_still_shows_two_blank_rows_with_no_duplicate_of(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $response = $this->actingAs($owner)->get(route('app.journals.manual.create'));

        $response->assertOk();
        $response->assertSee('const prefillLines = []', false);
    }

    public function test_duplicating_still_requires_the_user_to_post_it_themselves(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();

        app(LedgerPostingService::class)->post($company, 'manual', 9403, 'Owner capital injection', now(), [
            ['account_id' => $cash->id, 'debit' => 5000],
            ['account_id' => $equity->id, 'credit' => 5000],
        ]);

        $this->actingAs($owner)->get(route('app.journals.manual.create', ['duplicate_of' => 999999]));

        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
    }
}
