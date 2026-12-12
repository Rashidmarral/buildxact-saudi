<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\RecurringJournalEntry;
use App\Models\RecurringJournalEntryLine;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Add Duplicate/Copy for Invoices, Quotations, Manual Journal Entries"
 * stopped short of Recurring Journal Entries — the sibling feature most
 * likely to want a near-identical copy (same depreciation schedule,
 * different asset/account). Mirrors ManualJournalEntryDuplicateTest's
 * own scenarios for the new ?duplicate_of= handling on the create form.
 */
class RecurringJournalEntryDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Recurring JE Co.', 'slug' => 'recurring-je-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_duplicate_of_prefills_the_same_title_frequency_and_lines(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $rent = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();

        $source = RecurringJournalEntry::create([
            'company_id' => $company->id,
            'created_by' => $owner->id,
            'title' => 'Monthly office rent accrual',
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_run_date' => now()->toDateString(),
        ]);
        RecurringJournalEntryLine::create(['recurring_journal_entry_id' => $source->id, 'account_id' => $rent->id, 'debit' => 3000, 'memo' => 'Rent accrual']);
        RecurringJournalEntryLine::create(['recurring_journal_entry_id' => $source->id, 'account_id' => $equity->id, 'credit' => 3000]);

        $response = $this->actingAs($owner)->get(route('app.recurring-journal-entries.create', ['duplicate_of' => $source->id]));

        $response->assertOk();
        $response->assertSee('value="Monthly office rent accrual"', false);
        $response->assertSee('"debit":3000', false);
        $response->assertSee('"memo":"Rent accrual"', false);
        $response->assertSee('"account_id":'.$rent->id, false);
    }

    public function test_duplicate_of_never_prefills_another_companys_entry(): void
    {
        $companyA = $this->makeCompany();
        $cashA = Account::where('company_id', $companyA->id)->where('code', '1000')->firstOrFail();
        $equityA = Account::where('company_id', $companyA->id)->where('code', '3000')->firstOrFail();

        $source = RecurringJournalEntry::create([
            'company_id' => $companyA->id,
            'title' => 'Company A secret accrual',
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_run_date' => now()->toDateString(),
        ]);
        RecurringJournalEntryLine::create(['recurring_journal_entry_id' => $source->id, 'account_id' => $cashA->id, 'debit' => 1000]);
        RecurringJournalEntryLine::create(['recurring_journal_entry_id' => $source->id, 'account_id' => $equityA->id, 'credit' => 1000]);

        $companyB = $this->makeCompany();
        $ownerB = $this->makeOwner($companyB);

        $response = $this->actingAs($ownerB)->get(route('app.recurring-journal-entries.create', ['duplicate_of' => $source->id]));

        $response->assertOk();
        $response->assertDontSee('Company A secret accrual');
    }

    public function test_the_create_form_still_shows_two_blank_rows_with_no_duplicate_of(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $response = $this->actingAs($owner)->get(route('app.recurring-journal-entries.create'));

        $response->assertOk();
        $response->assertSee('const existingLines = []', false);
    }

    public function test_duplicating_still_requires_the_user_to_post_it_themselves(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();

        $source = RecurringJournalEntry::create([
            'company_id' => $company->id,
            'title' => 'Original recurrence',
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_run_date' => now()->toDateString(),
        ]);
        RecurringJournalEntryLine::create(['recurring_journal_entry_id' => $source->id, 'account_id' => $cash->id, 'debit' => 500]);
        RecurringJournalEntryLine::create(['recurring_journal_entry_id' => $source->id, 'account_id' => $equity->id, 'credit' => 500]);

        $this->actingAs($owner)->get(route('app.recurring-journal-entries.create', ['duplicate_of' => $source->id]));

        $this->assertSame(1, RecurringJournalEntry::where('company_id', $company->id)->count());
    }
}
