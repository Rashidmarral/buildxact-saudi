<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "there is no option to duplicate or copy invoice,quotation... look
 * for other competitors as well" — same "Copy" behavior as Invoice's
 * own duplicate(): a fresh number, today's issue date, a recalculated
 * expiry window, and a clean 'draft' status with no acceptance history
 * carried over.
 */
class QuotationDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeQuotation(Company $company, Client $client): Quotation
    {
        $quotation = Quotation::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'quotation_number' => 'QUO-'.uniqid(),
            'type' => 'quotation', 'status' => 'accepted', 'issue_date' => now()->subDays(20)->toDateString(),
            'expiry_date' => now()->subDays(5)->toDateString(), 'currency' => 'SAR', 'notes' => 'Valid for 15 days',
        ]);
        $quotation->items()->create(['description' => 'Site survey', 'quantity' => 1, 'unit_price' => 2000, 'vat_rate' => 15, 'line_total' => 2300, 'vat_amount' => 300, 'sort_order' => 0]);
        $quotation->recalculateTotals();

        return $quotation;
    }

    public function test_duplicating_an_accepted_quotation_creates_a_fresh_draft_with_the_same_lines(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Al Jeul Trading']);
        $quotation = $this->makeQuotation($company, $client);

        $response = $this->actingAs($owner)->post(route('app.quotations.duplicate', $quotation));

        $response->assertSessionDoesntHaveErrors();
        $new = Quotation::where('company_id', $company->id)->where('id', '!=', $quotation->id)->firstOrFail();

        $response->assertRedirect(route('app.quotations.edit', $new));
        $this->assertNotSame($quotation->quotation_number, $new->quotation_number);
        $this->assertSame('draft', $new->status);
        $this->assertSame($client->id, $new->client_id);
        $this->assertTrue($new->issue_date->isToday());
        $this->assertSame(15, (int) $new->issue_date->diffInDays($new->expiry_date));
        $this->assertCount(1, $new->items);
        $this->assertSame('Site survey', $new->items->first()->description);
        $this->assertEqualsWithDelta((float) $quotation->total, (float) $new->total, 0.01);
    }
}
