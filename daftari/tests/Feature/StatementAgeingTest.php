<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatementAgeingTest extends TestCase
{
    use RefreshDatabase;

    private function makeInvoice(Company $company, Client $client, string $no, int $dueDaysAgo, float $total): void
    {
        Invoice::forceCreate([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => $no, 'type' => 'standard',
            'status' => 'sent', 'issue_date' => now()->subDays($dueDaysAgo + 30), 'due_date' => now()->subDays($dueDaysAgo),
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'amount_paid' => 0, 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);
    }

    public function test_statement_groups_unpaid_invoices_by_age(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $user = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Acme']);

        $this->makeInvoice($company, $client, 'INV-A', -5, 100);   // not yet due
        $this->makeInvoice($company, $client, 'INV-B', 20, 200);   // 1-30
        $this->makeInvoice($company, $client, 'INV-C', 45, 300);   // 31-60
        $this->makeInvoice($company, $client, 'INV-D', 120, 400);  // over 90

        $response = $this->actingAs($user)->get(route('app.client-statements.show', $client).'?from='.now()->subMonths(6)->toDateString().'&to='.now()->toDateString());
        $response->assertOk()->assertSee('Ageing of what is owed');

        $ageing = $response->viewData('ageing');
        $this->assertEqualsWithDelta(100.0, $ageing['buckets']['current'], 0.01);
        $this->assertEqualsWithDelta(200.0, $ageing['buckets']['1_30'], 0.01);
        $this->assertEqualsWithDelta(300.0, $ageing['buckets']['31_60'], 0.01);
        $this->assertEqualsWithDelta(0.0, $ageing['buckets']['61_90'], 0.01);
        $this->assertEqualsWithDelta(400.0, $ageing['buckets']['over_90'], 0.01);
        $this->assertEqualsWithDelta(0.0, $ageing['other'], 0.01);
    }
}
