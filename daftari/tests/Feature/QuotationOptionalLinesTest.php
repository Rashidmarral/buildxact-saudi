<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Quotation;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuotationOptionalLinesTest extends TestCase
{
    use RefreshDatabase;

    private function setupOwner(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);

        return [$owner, $client];
    }

    private function payload(Client $client): array
    {
        return [
            'client_id' => $client->id,
            'type' => 'quotation',
            'issue_date' => now()->toDateString(),
            'expiry_date' => now()->addDays(14)->toDateString(),
            'items' => [
                ['description' => 'Main work', 'quantity' => 1, 'unit_price' => 1000, 'vat_rate' => 15],
                ['description' => 'Extra paint', 'quantity' => 1, 'unit_price' => 200, 'vat_rate' => 15, 'is_optional' => 1],
            ],
        ];
    }

    public function test_optional_line_is_left_out_of_totals_until_included_and_not_invoiced(): void
    {
        [$owner, $client] = $this->setupOwner();

        $this->actingAs($owner)->post(route('app.quotations.store'), $this->payload($client))->assertSessionHasNoErrors();
        $q = Quotation::firstOrFail();

        $this->assertEquals(1000, (float) $q->subtotal);
        $this->assertEquals(1150, (float) $q->total);
        $this->assertTrue($q->hasOptionalLines());

        $line = $q->items->firstWhere('is_optional', true);
        $this->actingAs($owner)->post(route('app.quotations.optional-line', [$q, $line->id]))->assertSessionHasNoErrors();

        $q->refresh();
        $this->assertEquals(1200, (float) $q->subtotal);
        $this->assertEquals(1380, (float) $q->total);

        // Printed lines carry the marker.
        $this->assertStringContainsString('Optional', $q->printLines()->firstWhere('id', $line->id)->description);

        // Toggle back out, then convert: the invoice must only carry counted lines.
        $this->actingAs($owner)->post(route('app.quotations.optional-line', [$q, $line->id]));
        $this->assertEquals(1150, (float) $q->fresh()->total);

        $this->actingAs($owner)->post(route('app.quotations.convert', $q->fresh()))->assertSessionHasNoErrors();
        $invoice = \App\Models\Invoice::firstOrFail();
        $this->assertCount(1, $invoice->items);
        $this->assertEquals(1150, (float) $invoice->total);
    }

    public function test_client_can_pick_extras_on_the_public_accept_page(): void
    {
        [$owner, $client] = $this->setupOwner();
        $this->actingAs($owner)->post(route('app.quotations.store'), $this->payload($client));
        $q = Quotation::firstOrFail();
        $q->update(['status' => 'issued']);
        $line = $q->items->firstWhere('is_optional', true);

        $this->post(route('public.quotations.accept', ['id' => $q->id, 'token' => $q->public_token]), [
            'accepted_by_name' => 'Buyer',
            'accepted_signature' => 'data:image/png;base64,AAAA',
            'optional_items' => [$line->id],
        ])->assertSessionHasNoErrors();

        $q->refresh();
        $this->assertSame('accepted', $q->status);
        $this->assertEquals(1380, (float) $q->total);
    }

    public function test_quotation_without_optional_lines_is_unchanged(): void
    {
        [$owner, $client] = $this->setupOwner();
        $payload = $this->payload($client);
        unset($payload['items'][1]['is_optional']);
        $this->actingAs($owner)->post(route('app.quotations.store'), $payload);
        $q = Quotation::firstOrFail();

        $this->assertFalse($q->hasOptionalLines());
        $this->assertEquals(1380, (float) $q->total);
    }
}
