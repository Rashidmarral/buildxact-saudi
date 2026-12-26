<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Client;
use App\Models\Company;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Add Duplicate/Copy for Invoices, Quotations, Manual Journal Entries"
 * stopped short of Recurring Invoices — "same recurring invoice,
 * different client" is the most obvious use case of all. Mirrors
 * ManualJournalEntryDuplicateTest's own scenarios for the new
 * ?duplicate_of= handling on the create form.
 */
class RecurringInvoiceDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Recurring Invoice Co.', 'slug' => 'recurring-invoice-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_duplicate_of_prefills_the_same_title_and_items(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Original Client LLC']);

        $source = RecurringInvoice::create([
            'company_id' => $company->id,
            'client_id' => $client->id,
            'created_by' => $owner->id,
            'title' => 'Monthly retainer',
            'type' => 'standard',
            'frequency' => 'monthly',
            'due_days' => 30,
            'start_date' => now()->toDateString(),
            'next_run_date' => now()->toDateString(),
        ]);
        RecurringInvoiceItem::create([
            'recurring_invoice_id' => $source->id, 'description' => 'Retainer fee',
            'quantity' => 1, 'unit_price' => 3000, 'vat_rate' => 15, 'sort_order' => 0,
        ]);

        $response = $this->actingAs($owner)->get(route('app.recurring-invoices.create', ['duplicate_of' => $source->id]));

        $response->assertOk();
        // Line items are rendered via Js::from()'s JSON.parse('...') form,
        // which escapes quotes as the literal six characters backslash-u-0-0-2-2
        // rather than emitting a real double quote.
        $response->assertSee('value="Monthly retainer"', false);
        $response->assertSee('\\u0022description\\u0022:\\u0022Retainer fee\\u0022', false);
        $response->assertSee('\\u0022unit_price\\u0022:3000', false);
    }

    public function test_duplicate_of_never_prefills_another_companys_entry(): void
    {
        $companyA = $this->makeCompany();
        $clientA = Client::create(['company_id' => $companyA->id, 'name' => 'Company A client']);
        $source = RecurringInvoice::create([
            'company_id' => $companyA->id, 'client_id' => $clientA->id,
            'title' => 'Company A secret retainer', 'type' => 'standard', 'frequency' => 'monthly',
            'due_days' => 30, 'start_date' => now()->toDateString(), 'next_run_date' => now()->toDateString(),
        ]);

        $companyB = $this->makeCompany();
        $ownerB = $this->makeOwner($companyB);

        $response = $this->actingAs($ownerB)->get(route('app.recurring-invoices.create', ['duplicate_of' => $source->id]));

        $response->assertOk();
        $response->assertDontSee('Company A secret retainer');
    }

    public function test_the_create_form_still_shows_one_blank_item_row_with_no_duplicate_of(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $response = $this->actingAs($owner)->get(route('app.recurring-invoices.create'));

        $response->assertOk();
        $response->assertSee('const EXISTING = []', false);
    }

    public function test_duplicating_still_requires_the_user_to_post_it_themselves(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);

        $source = RecurringInvoice::create([
            'company_id' => $company->id, 'client_id' => $client->id,
            'title' => 'Original recurrence', 'type' => 'standard', 'frequency' => 'monthly',
            'due_days' => 30, 'start_date' => now()->toDateString(), 'next_run_date' => now()->toDateString(),
        ]);

        $this->actingAs($owner)->get(route('app.recurring-invoices.create', ['duplicate_of' => $source->id]));

        $this->assertSame(1, RecurringInvoice::where('company_id', $company->id)->count());
    }
}
