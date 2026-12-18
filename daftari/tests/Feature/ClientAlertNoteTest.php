<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientAlertNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_alert_note_is_saved_and_offered_on_document_forms(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Acme', 'alert_note' => 'Cash only']);
        Client::create(['company_id' => $company->id, 'client_code' => 'C2', 'type' => 'company', 'name' => 'Plain']);

        foreach (['app.invoices.create', 'app.quotations.create', 'app.sales-orders.create'] as $route) {
            $this->actingAs($owner)->get(route($route))->assertOk()->assertSee('data-alert="Cash only"', false)->assertSee('pv-client-alert', false);
        }

        $this->actingAs($owner)->get(route('app.clients.edit', $client))->assertOk()->assertSee('Cash only');
    }

    public function test_alert_note_can_be_updated_and_cleared(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Acme']);

        $payload = ['type' => 'company', 'name' => 'Acme', 'client_code' => 'C1'];
        $this->actingAs($owner)->put(route('app.clients.update', $client), $payload + ['alert_note' => 'Check with accounts'])->assertSessionHasNoErrors();
        $this->assertSame('Check with accounts', $client->fresh()->alert_note);

        $this->actingAs($owner)->put(route('app.clients.update', $client), $payload + ['alert_note' => ''])->assertSessionHasNoErrors();
        $this->assertNull($client->fresh()->alert_note);
    }
}
