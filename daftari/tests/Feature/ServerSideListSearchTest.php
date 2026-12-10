<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Item;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The list toolbar's search box used to filter only the rows already on the
 * current page, so a record on page 2+ (e.g. a journal entry or product
 * pasted in full) could never be found. These lists now search server-side.
 */
class ServerSideListSearchTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Search Co.', 'slug' => 'search-'.uniqid(), 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_a_journal_entry_far_beyond_the_first_page_is_found_by_its_full_description(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();
        $ledger = app(LedgerPostingService::class);

        $ledger->postManual($company, 'Quarterly rent accrual for the Riyadh warehouse', now()->subDays(200), [
            ['account_id' => $cash->id, 'debit' => 123.45, 'credit' => 0, 'memo' => 'rent'],
            ['account_id' => $equity->id, 'debit' => 0, 'credit' => 123.45],
        ]);
        for ($i = 0; $i < 30; $i++) {
            $ledger->postManual($company, "Filler entry $i", now()->subDays($i), [
                ['account_id' => $cash->id, 'debit' => 1, 'credit' => 0],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 1],
            ]);
        }

        $page1 = $this->actingAs($owner)->get(route('app.journals.index'));
        $page1->assertDontSee('Quarterly rent accrual');

        $this->actingAs($owner)->get(route('app.journals.index', ['search' => 'Quarterly rent accrual for the Riyadh warehouse']))
            ->assertOk()->assertSee('Quarterly rent accrual')->assertDontSee('Filler entry 3');

        // Words in any order, an account name, and an exact amount all work too.
        $this->actingAs($owner)->get(route('app.journals.index', ['search' => 'warehouse accrual']))->assertSee('Quarterly rent accrual');
        $this->actingAs($owner)->get(route('app.journals.index', ['search' => '123.45']))->assertSee('Quarterly rent accrual')->assertDontSee('Filler entry 3');
    }

    public function test_a_product_beyond_the_first_page_is_found_by_its_full_name(): void
    {
        [$company, $owner] = $this->setUpCompany();
        for ($i = 0; $i < 40; $i++) {
            Item::create(['company_id' => $company->id, 'name' => sprintf('Aaa filler %02d', $i), 'unit_price' => 1]);
        }
        Item::create(['company_id' => $company->id, 'name' => 'Zinc Galvanised Roofing Sheet 3m', 'sku' => 'ZGR-3', 'unit_price' => 10]);

        $this->actingAs($owner)->get(route('app.items.index'))->assertDontSee('Zinc Galvanised Roofing Sheet 3m');
        $this->actingAs($owner)->get(route('app.items.index', ['search' => 'Zinc Galvanised Roofing Sheet 3m']))->assertSee('Zinc Galvanised Roofing Sheet 3m')->assertDontSee('Aaa filler 05');
        $this->actingAs($owner)->get(route('app.items.index', ['search' => 'zgr-3']))->assertSee('Zinc Galvanised');
    }

    public function test_like_wildcards_in_the_search_term_are_literal(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Client::create(['company_id' => $company->id, 'name' => 'Plain Client']);
        Client::create(['company_id' => $company->id, 'name' => '100% Cotton Ltd']);

        $this->actingAs($owner)->get(route('app.clients.index', ['search' => '%']))->assertSee('100% Cotton Ltd')->assertDontSee('Plain Client');
    }

    public function test_global_search_finds_journal_entries_and_accounts(): void
    {
        [$company, $owner] = $this->setUpCompany();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();
        app(LedgerPostingService::class)->postManual($company, 'Unique salvage write-off', now(), [
            ['account_id' => $cash->id, 'debit' => 5, 'credit' => 0], ['account_id' => $equity->id, 'debit' => 0, 'credit' => 5],
        ]);

        $json = $this->actingAs($owner)->getJson(route('app.search', ['q' => 'salvage write']))->assertOk()->json('groups');
        $this->assertContains('Journal entries', collect($json)->pluck('label')->all());

        $json = $this->actingAs($owner)->getJson(route('app.search', ['q' => 'Accounts Receivable']))->json('groups');
        $this->assertContains('Accounts', collect($json)->pluck('label')->all());
    }
}
