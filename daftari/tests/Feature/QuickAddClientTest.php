<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuickAddClientTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $c = Company::create(['name' => 'Q', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
    }

    public function test_a_client_can_be_created_from_the_form_dialog(): void
    {
        $u = $this->owner();
        $this->actingAs($u);

        $this->postJson(route('app.clients.quick'), ['type' => 'company', 'name' => 'Fresh Co', 'email' => 'a@b.sa'])
            ->assertOk()->assertJsonPath('name', 'Fresh Co');

        $this->assertSame(1, Client::where('company_id', $u->company_id)->where('name', 'Fresh Co')->count());
    }

    public function test_a_name_that_already_exists_is_refused_and_the_name_is_required(): void
    {
        $u = $this->owner();
        $this->actingAs($u);
        Client::create(['company_id' => $u->company_id, 'name' => 'Acme']);

        $this->postJson(route('app.clients.quick'), ['type' => 'company', 'name' => 'acme'])->assertStatus(422);
        $this->postJson(route('app.clients.quick'), ['type' => 'company'])->assertStatus(422);
        $this->assertSame(1, Client::count());
    }

    public function test_the_invoice_and_quotation_forms_offer_the_dialog(): void
    {
        $this->actingAs($this->owner());

        $this->get(route('app.invoices.create'))->assertOk()->assertSee('New client');
        $this->get(route('app.quotations.create'))->assertOk()->assertSee('New client');
    }
}
