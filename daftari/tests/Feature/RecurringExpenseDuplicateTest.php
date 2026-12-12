<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\RecurringExpense;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Add Duplicate/Copy for Invoices, Quotations, Manual Journal Entries"
 * stopped short of Recurring Expenses — the same near-identical-copy
 * need applies ("same rent schedule, different property"). Mirrors
 * ManualJournalEntryDuplicateTest's own scenarios for the new
 * ?duplicate_of= handling on the create form.
 */
class RecurringExpenseDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Recurring Expense Co.', 'slug' => 'recurring-expense-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_duplicate_of_prefills_the_same_fields(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $source = RecurringExpense::create([
            'company_id' => $company->id,
            'created_by' => $owner->id,
            'title' => 'Monthly office rent',
            'vendor_name' => 'Acme Properties',
            'gross_amount' => 5000,
            'tax_category' => 'standard_15',
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_run_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($owner)->get(route('app.recurring-expenses.create', ['duplicate_of' => $source->id]));

        $response->assertOk();
        $response->assertSee('value="Monthly office rent"', false);
        $response->assertSee('value="Acme Properties"', false);
        $response->assertSee('value="5000"', false);
    }

    public function test_duplicate_of_never_prefills_another_companys_entry(): void
    {
        $companyA = $this->makeCompany();
        $source = RecurringExpense::create([
            'company_id' => $companyA->id,
            'title' => 'Company A secret subscription',
            'vendor_name' => 'Secret Vendor',
            'gross_amount' => 1000,
            'tax_category' => 'standard_15',
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_run_date' => now()->toDateString(),
        ]);

        $companyB = $this->makeCompany();
        $ownerB = $this->makeOwner($companyB);

        $response = $this->actingAs($ownerB)->get(route('app.recurring-expenses.create', ['duplicate_of' => $source->id]));

        $response->assertOk();
        $response->assertDontSee('Company A secret subscription');
        $response->assertDontSee('Secret Vendor');
    }

    public function test_the_create_form_still_shows_a_blank_form_with_no_duplicate_of(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $response = $this->actingAs($owner)->get(route('app.recurring-expenses.create'));

        $response->assertOk();
        $response->assertDontSee('value="Monthly office rent"', false);
    }

    public function test_duplicating_still_requires_the_user_to_post_it_themselves(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $source = RecurringExpense::create([
            'company_id' => $company->id,
            'title' => 'Original recurrence',
            'gross_amount' => 500,
            'tax_category' => 'standard_15',
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'next_run_date' => now()->toDateString(),
        ]);

        $this->actingAs($owner)->get(route('app.recurring-expenses.create', ['duplicate_of' => $source->id]));

        $this->assertSame(1, RecurringExpense::where('company_id', $company->id)->count());
    }
}
