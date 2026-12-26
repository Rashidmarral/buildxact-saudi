<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "there is no option to duplicate or copy invoice... that helps users
 * do their work more fast... look for other competitors as well" —
 * QuickBooks/Xero/Zoho all offer "Copy"/"Duplicate" on an invoice: same
 * client and lines, a fresh number and today's date, opened as a new
 * draft for review rather than instantly sent — none of a sent
 * invoice's ZATCA/payment history ever belongs to a document that
 * hasn't actually been issued yet.
 */
class InvoiceDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeInvoice(Company $company, Client $client, array $overrides = []): Invoice
    {
        $invoice = Invoice::create(array_merge([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'type' => 'standard', 'status' => 'sent', 'issue_date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDays(10)->toDateString(), 'currency' => 'SAR', 'retention_rate' => 5,
            'notes' => 'Thank you for your business',
        ], $overrides));
        $invoice->items()->create(['description' => 'Consulting', 'quantity' => 2, 'unit_price' => 500, 'vat_rate' => 15, 'line_total' => 1150, 'vat_amount' => 150, 'sort_order' => 0]);
        $invoice->recalculateTotals();

        return $invoice;
    }

    public function test_duplicating_a_sent_invoice_creates_a_fresh_draft_with_the_same_lines(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Jeul Trading']);
        $project = Project::create(['company_id' => $company->id, 'code' => 'PRJ-1', 'name' => 'Jamum', 'status' => 'active']);
        $invoice = $this->makeInvoice($company, $client, ['project_id' => $project->id]);

        $response = $this->actingAs($owner)->post(route('app.invoices.duplicate', $invoice));

        $response->assertSessionDoesntHaveErrors();
        $new = Invoice::where('company_id', $company->id)->where('id', '!=', $invoice->id)->firstOrFail();

        $response->assertRedirect(route('app.invoices.edit', $new));
        $this->assertNotSame($invoice->invoice_number, $new->invoice_number);
        $this->assertSame('draft', $new->status);
        $this->assertSame($client->id, $new->client_id);
        $this->assertSame($project->id, $new->project_id);
        $this->assertEqualsWithDelta(0.0, $new->amount_paid, 0.01);
        $this->assertTrue($new->issue_date->isToday());
        $this->assertCount(1, $new->items);
        $this->assertSame('Consulting', $new->items->first()->description);
        $this->assertEqualsWithDelta((float) $invoice->total, (float) $new->total, 0.01);
    }

    public function test_the_duplicate_button_is_always_available_regardless_of_status(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Jeul Trading']);
        $invoice = $this->makeInvoice($company, $client, ['status' => 'paid']);

        $response = $this->actingAs($owner)->get(route('app.invoices.show', $invoice));

        $response->assertOk();
        $response->assertSee(route('app.invoices.duplicate', $invoice), false);
    }
}
