<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuotationRevisionTest extends TestCase
{
    use RefreshDatabase;

    private function quote(Company $c, Client $cl, string $status): Quotation
    {
        $q = Quotation::create(['company_id' => $c->id, 'client_id' => $cl->id, 'quotation_number' => 'QT-'.uniqid(), 'type' => 'quotation', 'status' => $status, 'issue_date' => now(), 'expiry_date' => now()->addDays(30), 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'discount_type' => 'fixed', 'discount_value' => 0]);
        QuotationItem::create(['quotation_id' => $q->id, 'description' => 'Pump', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => 15, 'line_total' => 100, 'sort_order' => 0]);

        return $q;
    }

    public function test_revising_keeps_the_old_version_and_chains_numbers(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);
        $v1 = $this->quote($company, $client, 'issued');

        $this->actingAs($owner)->post(route('app.quotations.revise', $v1))->assertRedirect();
        $v2 = Quotation::where('revision_of_id', $v1->id)->firstOrFail();
        $this->assertSame($v1->quotation_number.'-R2', $v2->quotation_number);
        $this->assertSame('draft', $v2->status);
        $this->assertSame(1, $v2->items()->count());
        $this->assertSame('superseded', $v1->fresh()->status);

        // Issue v2, revise again: R3, chained to the same root, and v2 is superseded.
        $v2->update(['status' => 'issued']);
        $this->actingAs($owner)->post(route('app.quotations.revise', $v2));
        $v3 = Quotation::where('revision_number', 3)->firstOrFail();
        $this->assertSame($v1->id, (int) $v3->revision_of_id);
        $this->assertSame($v1->quotation_number.'-R3', $v3->quotation_number);
        $this->assertCount(3, $v3->revisionChain());

        $this->actingAs($owner)->get(route('app.quotations.show', $v3))->assertOk()->assertSee('Version history');
    }

    public function test_accepted_converted_and_superseded_quotes_cannot_be_revised(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);

        foreach (['accepted', 'converted', 'superseded', 'draft'] as $status) {
            $q = $this->quote($company, $client, $status);
            $this->actingAs($owner)->post(route('app.quotations.revise', $q))->assertSessionHasErrors('quotation');
            $this->assertSame($status, $q->fresh()->status);
        }
        $this->assertSame(0, Quotation::whereNotNull('revision_of_id')->count());
    }

    public function test_the_client_cannot_accept_a_superseded_version(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);
        $old = $this->quote($company, $client, 'superseded');
        $this->assertFalse($old->isActionable());
    }
}
