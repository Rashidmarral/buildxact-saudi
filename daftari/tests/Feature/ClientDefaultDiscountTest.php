<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientDefaultDiscountTest extends TestCase
{
    use RefreshDatabase;

    private function world(bool $enabled): array
    {
        $company = Company::create(['name' => 'DD Co', 'slug' => 'dd-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $company->forceFill(['client_default_discount_enabled' => $enabled])->save();
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Key Account', 'default_discount_percent' => 7.5]);

        return [$company, $owner, $client];
    }

    public function test_off_by_default_nothing_is_shown_on_any_form(): void
    {
        [$company, $owner, $client] = $this->world(false);
        $this->actingAs($owner);

        $this->get(route('app.clients.edit', $client))->assertOk()->assertDontSee('Default discount for this client');
        $this->get(route('app.invoices.create'))->assertOk()->assertDontSee('data-default-discount', false);
        $this->get(route('app.quotations.create'))->assertOk()->assertDontSee('data-default-discount', false);
    }

    public function test_enabled_the_client_form_and_document_forms_carry_the_discount(): void
    {
        [$company, $owner, $client] = $this->world(true);
        $this->actingAs($owner);

        $this->get(route('app.clients.edit', $client))->assertOk()->assertSee('Default discount for this client')->assertSee('7.50', false);
        $this->get(route('app.invoices.create'))->assertOk()->assertSee('data-default-discount="7.50"', false);
        $this->get(route('app.quotations.create'))->assertOk()->assertSee('data-default-discount="7.50"', false);
    }

    public function test_the_percentage_is_validated_and_saved_on_the_client(): void
    {
        [$company, $owner, $client] = $this->world(true);
        $this->actingAs($owner);

        $payload = ['name' => 'Key Account', 'client_code' => 'C1', 'type' => 'company'];
        $this->put(route('app.clients.update', $client), array_merge($payload, ['default_discount_percent' => 120]))->assertSessionHasErrors('default_discount_percent');
        $this->put(route('app.clients.update', $client), array_merge($payload, ['default_discount_percent' => 12.5]))->assertSessionHasNoErrors();
        $this->assertEquals(12.5, (float) $client->fresh()->default_discount_percent);
    }
}
