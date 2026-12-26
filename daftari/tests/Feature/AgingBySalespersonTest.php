<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Salesperson;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgingBySalespersonTest extends TestCase
{
    use RefreshDatabase;

    public function test_receivables_aging_can_be_limited_to_one_salesperson(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $omar = Salesperson::create(['company_id' => $company->id, 'name' => 'Omar', 'commission_rate' => 5, 'is_active' => true]);
        $lina = Salesperson::create(['company_id' => $company->id, 'name' => 'Lina', 'commission_rate' => 5, 'is_active' => true]);
        $a = Client::create(['company_id' => $company->id, 'name' => 'Alpha Co']);
        $b = Client::create(['company_id' => $company->id, 'name' => 'Beta Co']);
        $mk = fn ($client, $sp, $n) => Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'salesperson_id' => $sp->id, 'invoice_number' => $n, 'type' => 'standard',
            'status' => 'sent', 'issue_date' => now()->subDays(40)->toDateString(), 'due_date' => now()->subDays(10)->toDateString(), 'subtotal' => 100, 'total' => 115, 'vat_total' => 15, 'currency' => 'SAR', 'exchange_rate' => 1]);
        $mk($a, $omar, 'I-1');
        $mk($b, $lina, 'I-2');

        $this->actingAs($owner);
        $this->get(route('app.reports.aging'))->assertOk()->assertSee('Alpha Co')->assertSee('Beta Co');
        $this->get(route('app.reports.aging', ['salesperson_id' => $omar->id]))->assertOk()->assertSee('Alpha Co')->assertDontSee('Beta Co');
        $csv = $this->get(route('app.reports.aging', ['salesperson_id' => $omar->id, 'export' => 'csv']))->assertOk()->baseResponse;
        ob_start();
        $csv->sendContent();
        $text = ob_get_clean();
        $this->assertStringContainsString('Alpha Co', $text);
        $this->assertStringNotContainsString('Beta Co', $text);
        $this->get(route('app.reports.aging', ['type' => 'payables', 'salesperson_id' => $omar->id]))->assertOk();
    }
}
