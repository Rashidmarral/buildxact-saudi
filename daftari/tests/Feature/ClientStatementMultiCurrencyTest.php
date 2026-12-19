<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ClientStatementController::buildStatement() folded every invoice/
 * payment total straight into one running balance with no currency
 * check — a client billed in more than one currency previously got a
 * statement that silently summed, say, SAR totals and USD totals
 * together into one meaningless number, every row displayed with the
 * base currency's symbol regardless (Money::format()'s own default).
 * The statement now builds for exactly one currency at a time.
 */
class ClientStatementMultiCurrencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $plan = Plan::create([
            'name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000,
            'is_active' => true, 'has_client_statements' => true,
        ]);
        $company = Company::create(['name' => 'Multi Currency Co.', 'slug' => 'mcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Subscription::create([
            'company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active',
            'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth(),
        ]);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeInvoice(Company $company, Client $client, string $number, float $total, string $currency): Invoice
    {
        return Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id,
            'invoice_number' => $number, 'status' => 'sent', 'issue_date' => now()->subDays(10), 'due_date' => now()->addDays(30),
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'currency' => $currency, 'exchange_rate' => 1,
        ]);
    }

    public function test_a_single_currency_clients_statement_is_unaffected(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Single Currency Client']);
        $this->makeInvoice($company, $client, 'INV-1', 1000, 'SAR');

        $response = $this->actingAs($owner)->get(route('app.client-statements.show', $client));

        $response->assertOk();
        $response->assertViewHas('currency', 'SAR');
        $response->assertViewHas('currencies', ['SAR']);
        $response->assertViewHas('totalInvoiced', 1000.0);
    }

    public function test_a_multi_currency_clients_statement_only_totals_the_selected_currency(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);
        $this->makeInvoice($company, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($company, $client, 'INV-USD-1', 500, 'USD');

        // Default (no ?currency=) view resolves to the company's own
        // base currency and must never blend in the USD invoice.
        $defaultResponse = $this->actingAs($owner)->get(route('app.client-statements.show', $client));
        $defaultResponse->assertOk();
        $defaultResponse->assertViewHas('currency', 'SAR');
        $defaultResponse->assertViewHas('totalInvoiced', 1000.0);

        $usdResponse = $this->actingAs($owner)->get(route('app.client-statements.show', ['client' => $client, 'currency' => 'USD']));
        $usdResponse->assertOk();
        $usdResponse->assertViewHas('currency', 'USD');
        $usdResponse->assertViewHas('totalInvoiced', 500.0);

        // Available currencies include both, sorted.
        $defaultResponse->assertViewHas('currencies', ['SAR', 'USD']);
    }

    public function test_a_currency_the_client_was_never_invoiced_in_is_ignored_and_falls_back_to_base_currency(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Single Currency Client']);
        $this->makeInvoice($company, $client, 'INV-1', 1000, 'SAR');

        $response = $this->actingAs($owner)->get(route('app.client-statements.show', ['client' => $client, 'currency' => 'EUR']));

        $response->assertOk();
        $response->assertViewHas('currency', 'SAR');
    }

    public function test_the_initial_balance_only_applies_to_the_base_currency_view(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Opening Balance Client', 'initial_balance' => 200]);
        $this->makeInvoice($company, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($company, $client, 'INV-USD-1', 500, 'USD');

        $sarResponse = $this->actingAs($owner)->get(route('app.client-statements.show', ['client' => $client, 'currency' => 'SAR']));
        $sarResponse->assertViewHas('openingBalance', 200.0);

        $usdResponse = $this->actingAs($owner)->get(route('app.client-statements.show', ['client' => $client, 'currency' => 'USD']));
        $usdResponse->assertViewHas('openingBalance', 0.0);
    }

    public function test_the_pdf_download_respects_the_selected_currency(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Multi Currency Client']);
        $this->makeInvoice($company, $client, 'INV-SAR-1', 1000, 'SAR');
        $this->makeInvoice($company, $client, 'INV-USD-1', 500, 'USD');

        $response = $this->actingAs($owner)->get(route('app.client-statements.pdf', ['client' => $client, 'currency' => 'USD']));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
    }
}
