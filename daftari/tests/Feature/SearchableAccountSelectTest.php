<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "31 blade files app-wide use a bare <select> for account_id with no
 * type-ahead library anywhere in the app" — Tom Select now progressively
 * enhances the account pickers on the highest-consequence forms (Journal
 * Entry, Account Mapping) via window.initSearchableSelect() (resources/
 * js/app.js), without changing the underlying <select name="..."> used
 * for form submission — these are DOM-presence smoke tests; the actual
 * search/filter behavior is a browser-side (Tom Select) concern already
 * verified interactively, not something PHPUnit can exercise.
 */
class SearchableAccountSelectTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Searchable Select Co.', 'slug' => 'searchsel-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_the_account_mapping_selects_carry_the_searchable_select_hook(): void
    {
        [, $owner] = $this->makeOwner();

        $response = $this->actingAs($owner)->get(route('app.accounts.index'));

        $response->assertOk();
        $response->assertSee('account-mapping-select', false);
        $response->assertSee('window.initSearchableSelect', false);
    }

    public function test_the_manual_journal_entry_form_loads_the_searchable_select_script(): void
    {
        [, $owner] = $this->makeOwner();

        $response = $this->actingAs($owner)->get(route('app.journals.manual.create'));

        $response->assertOk();
        $response->assertSee('window.initSearchableSelect', false);
    }

    public function test_the_recurring_journal_entry_form_loads_the_searchable_select_script(): void
    {
        [, $owner] = $this->makeOwner();

        $response = $this->actingAs($owner)->get(route('app.recurring-journal-entries.create'));

        $response->assertOk();
        $response->assertSee('window.initSearchableSelect', false);
    }

    public function test_account_mapping_submission_still_works_exactly_as_before(): void
    {
        [$company, $owner] = $this->makeOwner();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        $this->actingAs($owner)->post(route('app.accounts.mappings.update'), [
            'key' => 'DEFAULT_CASH', 'account_id' => $cash->id,
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame($cash->id, AccountMapping::where('company_id', $company->id)->where('key', 'DEFAULT_CASH')->first()->account_id);
    }
}
