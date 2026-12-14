<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientDefaultVatTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
    }

    public function test_client_default_vat_rate_is_saved_and_cleared(): void
    {
        $u = $this->owner();
        $this->actingAs($u);
        $client = Client::create(['company_id' => $u->company_id, 'name' => 'Export Co', 'type' => 'company', 'is_vat_registered' => false, 'default_vat_rate' => 0]);

        $this->assertSame('0.00', (string) $client->fresh()->default_vat_rate);
        $client->update(['default_vat_rate' => null]);
        $this->assertNull($client->fresh()->default_vat_rate);
    }

    public function test_invoice_form_carries_the_default_on_the_client_option(): void
    {
        $u = $this->owner();
        $this->actingAs($u);
        Client::create(['company_id' => $u->company_id, 'name' => 'Export Co', 'type' => 'company', 'is_vat_registered' => false, 'default_vat_rate' => 0]);
        Client::create(['company_id' => $u->company_id, 'name' => 'Local Co', 'type' => 'company', 'is_vat_registered' => true]);

        $html = $this->get(route('app.invoices.create'))->assertOk()->getContent();
        $this->assertStringContainsString('data-default-vat="0.00"', $html);
        $this->assertStringContainsString('data-default-vat=""', $html);
        $this->assertStringContainsString('clientVatOverride', $html);
        $this->get(route('app.quotations.create'))->assertOk()->assertSee('data-default-vat="0.00"', false);
    }

    public function test_rate_over_100_is_rejected(): void
    {
        $u = $this->owner();
        $this->actingAs($u);
        $this->post(route('app.clients.store'), ['name' => 'X', 'type' => 'company', 'is_vat_registered' => 0, 'default_vat_rate' => 150])
            ->assertSessionHasErrors('default_vat_rate');
    }
}
