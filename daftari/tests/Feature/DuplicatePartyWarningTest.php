<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DuplicatePartyWarningTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): array
    {
        $company = Company::create(['name' => 'Dup Co.', 'slug' => 'dup-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        return [$company];
    }

    private function clientPayload(array $x = []): array
    {
        return $x + ['client_code' => 'C-'.uniqid(), 'type' => 'company', 'name' => 'Al Noor Trading', 'is_vat_registered' => 0];
    }

    public function test_a_second_client_with_the_same_name_is_held_with_a_warning(): void
    {
        [$company] = $this->owner();
        Client::create(['company_id' => $company->id, 'client_code' => 'C-1', 'type' => 'company', 'name' => 'Al Noor Trading']);

        $this->post(route('app.clients.store'), $this->clientPayload(['name' => '  al noor   TRADING ']))
            ->assertRedirect()->assertSessionHas('duplicate_matches');

        $this->assertSame(1, Client::count());
    }

    public function test_ticking_save_anyway_creates_it(): void
    {
        [$company] = $this->owner();
        Client::create(['company_id' => $company->id, 'client_code' => 'C-1', 'type' => 'company', 'name' => 'Al Noor Trading']);

        $this->post(route('app.clients.store'), $this->clientPayload(['confirm_duplicate' => 1]))
            ->assertSessionDoesntHaveErrors()->assertSessionMissing('duplicate_matches');

        $this->assertSame(2, Client::count());
    }

    public function test_a_different_name_is_not_held(): void
    {
        [$company] = $this->owner();
        Client::create(['company_id' => $company->id, 'client_code' => 'C-1', 'type' => 'company', 'name' => 'Al Noor Trading']);

        $this->post(route('app.clients.store'), $this->clientPayload(['name' => 'Another Company']))
            ->assertSessionMissing('duplicate_matches');

        $this->assertSame(2, Client::count());
    }

    public function test_the_warning_names_the_match_and_offers_the_tick(): void
    {
        [$company] = $this->owner();
        Client::create(['company_id' => $company->id, 'client_code' => 'C-1', 'type' => 'company', 'name' => 'Al Noor Trading']);

        $this->from(route('app.clients.create'))->post(route('app.clients.store'), $this->clientPayload());

        $this->get(route('app.clients.create'))->assertSee('already on file')->assertSee('Al Noor Trading')->assertSee('confirm_duplicate', false);
    }

    public function test_editing_a_record_that_is_already_a_duplicate_does_not_nag_when_nothing_identifying_changed(): void
    {
        [$company] = $this->owner();
        Client::create(['company_id' => $company->id, 'client_code' => 'C-1', 'type' => 'company', 'name' => 'Al Noor Trading']);
        $twin = Client::create(['company_id' => $company->id, 'client_code' => 'C-2', 'type' => 'company', 'name' => 'Al Noor Trading']);

        $this->put(route('app.clients.update', $twin), $this->clientPayload(['client_code' => 'C-2', 'notes' => 'changed']))
            ->assertSessionMissing('duplicate_matches');

        $this->assertSame('changed', $twin->fresh()->notes);
    }

    public function test_it_ignores_the_record_itself_and_other_companies(): void
    {
        [$company] = $this->owner();
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Client::withoutGlobalScopes()->create(['company_id' => $other->id, 'client_code' => 'X-1', 'type' => 'company', 'name' => 'Al Noor Trading']);

        $this->post(route('app.clients.store'), $this->clientPayload())->assertSessionMissing('duplicate_matches');

        $this->assertSame(1, Client::count());
    }

    public function test_suppliers_are_checked_by_vat_number_too(): void
    {
        [$company] = $this->owner();
        Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S-1', 'type' => 'company', 'name' => 'Steel House', 'vat_number' => '300000000000003']);

        $this->post(route('app.suppliers.store'), [
            'supplier_code' => 'S-2', 'type' => 'company', 'name' => 'Different Name', 'is_vat_registered' => 1, 'vat_number' => '300000000000003',
        ])->assertSessionHas('duplicate_matches');

        $this->assertSame(1, Supplier::count());
    }
}
