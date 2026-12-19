<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartyOverviewTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $user = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $user];
    }

    public function test_client_overview_shows_outstanding_and_overdue(): void
    {
        [$company, $user] = $this->setUpCompany();
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Acme Trading', 'credit_limit' => 100]);

        Invoice::forceCreate([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1', 'type' => 'standard',
            'status' => 'sent', 'issue_date' => now()->subDays(40), 'due_date' => now()->subDays(10),
            'subtotal' => 200, 'vat_total' => 30, 'total' => 230, 'amount_paid' => 0, 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);
        Invoice::forceCreate([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-2', 'type' => 'standard',
            'status' => 'draft', 'issue_date' => now(), 'due_date' => now()->addDays(10),
            'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150, 'amount_paid' => 0, 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);

        $overview = \App\Support\PartyOverview::forClient($client);
        $this->assertSame(1, $overview['invoice_count']);
        $this->assertEqualsWithDelta(230.0, $overview['outstanding'], 0.01);
        $this->assertEqualsWithDelta(230.0, $overview['overdue'], 0.01);
        $this->assertSame(1, $overview['overdue_count']);

        $this->actingAs($user)->get(route('app.clients.show', $client))
            ->assertOk()->assertSee('Acme Trading')->assertSee('INV-1')->assertDontSee('INV-2')
            ->assertSee('This client owes more than their credit limit.');
    }

    public function test_other_companys_client_is_not_visible(): void
    {
        [$company, $user] = $this->setUpCompany();
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = Client::create(['company_id' => $other->id, 'client_code' => 'C9', 'type' => 'company', 'name' => 'Foreign']);

        $this->actingAs($user)->get(route('app.clients.show', $foreign->id))->assertNotFound();
    }

    public function test_supplier_overview_and_list_columns_render(): void
    {
        [$company, $user] = $this->setUpCompany();
        $supplier = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S1', 'name' => 'Steel Co']);

        Bill::forceCreate([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'posted',
            'bill_date' => now()->subDays(20), 'due_date' => now()->subDays(5),
            'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'amount_paid' => 0, 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);

        $overview = \App\Support\PartyOverview::forSupplier($supplier);
        $this->assertEqualsWithDelta(115.0, $overview['outstanding'], 0.01);
        $this->assertEqualsWithDelta(115.0, $overview['overdue'], 0.01);

        $this->actingAs($user)->get(route('app.suppliers.show', $supplier))->assertOk()->assertSee('Steel Co')->assertSee('B-1');
        $this->actingAs($user)->get(route('app.suppliers.index'))->assertOk()->assertSee('We owe');
        Client::create(['company_id' => $company->id, 'client_code' => 'C2', 'type' => 'company', 'name' => 'Listed Client']);
        $this->actingAs($user)->get(route('app.clients.index'))->assertOk()->assertSee('Outstanding');
    }
}
