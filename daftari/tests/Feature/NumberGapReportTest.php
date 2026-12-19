<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Reports\NumberGapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NumberGapReportTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(Company $company, Client $client, string $number, string $status = 'sent'): Invoice
    {
        return Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => $number, 'issue_date' => now(), 'due_date' => now(), 'status' => $status, 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'discount_type' => 'fixed', 'discount_value' => 0]);
    }

    private function setupCompany(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);

        return [$company, $owner, $client];
    }

    public function test_missing_and_deleted_numbers_are_found_but_cancelled_ones_are_not_gaps(): void
    {
        [$company, $owner, $client] = $this->setupCompany();
        $this->invoice($company, $client, 'INV-2026-00001');
        $this->invoice($company, $client, 'INV-2026-00002', 'cancelled');
        // 00003 and 00004 never exist; 00005 exists but was deleted; 00006 exists.
        $this->invoice($company, $client, 'INV-2026-00005', 'draft')->delete();
        $this->invoice($company, $client, 'INV-2026-00006');

        $series = app(NumberGapService::class)->forType($company, 'invoices');

        $this->assertCount(1, $series);
        $this->assertSame('INV-2026', $series[0]['series']);
        $this->assertSame(['INV-2026-00003', 'INV-2026-00004'], $series[0]['missing']);
        $this->assertSame(['INV-2026-00005'], $series[0]['deleted']);
        $this->assertSame(4, $series[0]['count']);

        $this->actingAs($owner)->get(route('app.reports.number-gaps', ['type' => 'invoices']))
            ->assertOk()->assertSee('INV-2026-00003')->assertSee('Missing numbers');
    }

    public function test_each_series_is_checked_on_its_own_and_other_companies_are_ignored(): void
    {
        [$company, , $client] = $this->setupCompany();
        [$other, , $otherClient] = $this->setupCompany();
        $this->invoice($company, $client, 'A-00001');
        $this->invoice($company, $client, 'A-00002');
        $this->invoice($company, $client, 'B-00007');
        $this->invoice($other, $otherClient, 'A-00009');

        $series = app(NumberGapService::class)->forType($company, 'invoices');

        $this->assertCount(2, $series);
        foreach ($series as $s) {
            $this->assertSame([], $s['missing']);
        }
    }

    public function test_unknown_type_is_not_found(): void
    {
        [, $owner] = $this->setupCompany();
        $this->actingAs($owner)->get(route('app.reports.number-gaps', ['type' => 'nope']))->assertNotFound();
    }
}
