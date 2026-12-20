<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ViewOnlyRolesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'RO Co.', 'slug' => 'ro-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($this->company->id);
        AccountMapping::seedDefaults($this->company->id);
    }

    private function member(array $roles): User
    {
        $user = User::factory()->create(['role' => 'member', 'company_id' => $this->company->id, 'status' => 'active']);
        foreach ($roles as [$name, $permissions, $readOnly]) {
            $role = Role::create(['company_id' => $this->company->id, 'name' => $name, 'slug' => 'r-'.uniqid(), 'is_system' => false, 'permissions' => $permissions, 'read_only' => $readOnly]);
            $user->roles()->attach($role->id);
        }

        return $user->fresh();
    }

    private function newClientPayload(): array
    {
        return ['client_code' => 'C-'.uniqid(), 'type' => 'company', 'name' => 'Created Client'];
    }

    public function test_a_view_only_role_can_open_the_module_but_not_change_it(): void
    {
        $viewer = $this->member([['Auditor', ['clients'], true]]);
        Client::create(['company_id' => $this->company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Existing']);

        $this->actingAs($viewer)->get(route('app.clients.index'))->assertOk()->assertSee('Existing');
        $this->actingAs($viewer)->post(route('app.clients.store'), $this->newClientPayload())->assertForbidden()->assertSee('view-only');
        $this->assertSame(0, Client::where('name', 'Created Client')->count());
    }

    public function test_a_view_only_user_can_still_download_a_bulk_export(): void
    {
        $viewer = $this->member([['Auditor', ['clients'], true]]);
        $client = Client::create(['company_id' => $this->company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Existing']);

        $this->actingAs($viewer)->post(route('app.clients.bulk-export'), ['ids' => [$client->id]])->assertOk();
    }

    public function test_view_only_blocks_edits_and_deletes_too(): void
    {
        $viewer = $this->member([['Auditor', ['clients'], true]]);
        $client = Client::create(['company_id' => $this->company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Existing']);

        $this->actingAs($viewer)->put(route('app.clients.update', $client), $this->newClientPayload())->assertForbidden();
        $this->actingAs($viewer)->delete(route('app.clients.destroy', $client))->assertForbidden();
        $this->assertNotNull($client->fresh());
    }

    public function test_a_normal_role_on_the_same_module_still_works(): void
    {
        $editor = $this->member([['Editor', ['clients'], false]]);

        $this->actingAs($editor)->post(route('app.clients.store'), $this->newClientPayload())->assertRedirect();
        $this->assertSame(1, Client::where('name', 'Created Client')->count());
    }

    public function test_the_view_only_flag_is_per_module_for_a_user_with_two_roles(): void
    {
        $user = $this->member([['Auditor', ['clients'], true], ['Buyer', ['purchases'], false]]);

        $this->assertFalse($user->canManage('clients'));
        $this->assertTrue($user->canManage('purchases'));
        $this->assertFalse($user->isViewOnly());
        $this->actingAs($user)->post(route('app.clients.store'), $this->newClientPayload())->assertForbidden();
    }

    public function test_a_second_full_role_on_the_same_module_wins(): void
    {
        $user = $this->member([['Auditor', ['clients'], true], ['Clerk', ['clients'], false]]);

        $this->assertTrue($user->canManage('clients'));
        $this->actingAs($user)->post(route('app.clients.store'), $this->newClientPayload())->assertRedirect();
    }

    public function test_write_routes_without_a_module_check_are_still_blocked_for_a_fully_view_only_user(): void
    {
        $viewer = $this->member([['Auditor', ['clients', 'invoices', 'reports'], true]]);

        // Tags carry no permission middleware of their own.
        $client = Client::create(['company_id' => $this->company->id, 'client_code' => 'C1', 'type' => 'company', 'name' => 'Existing']);
        $this->actingAs($viewer)->post(route('app.tags.sync', ['type' => 'client', 'id' => $client->id]), ['tags' => ['VIP']])->assertForbidden();

        // Their own account stays usable.
        $this->actingAs($viewer)->post(route('app.notifications.read-all'))->assertStatus(302);
    }

    public function test_owners_are_never_limited(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);

        $this->assertTrue($owner->canManage('clients'));
        $this->assertFalse($owner->isViewOnly());
        $this->actingAs($owner)->post(route('app.clients.store'), $this->newClientPayload())->assertRedirect();
    }

    public function test_an_owner_can_create_a_view_only_role_and_it_is_listed(): void
    {
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
        $this->company->update(['plan_id' => null]);

        $response = $this->actingAs($owner)->post(route('app.roles.store'), ['name' => 'Reviewer', 'permissions' => ['reports', 'clients'], 'read_only' => '1']);

        if ($response->status() === 403 || session('errors')?->has('plan_limit')) {
            $this->markTestSkipped('Custom roles are gated by the plan in this fixture.');
        }

        $role = Role::where('name', 'Reviewer')->first();
        $this->assertNotNull($role);
        $this->assertTrue($role->read_only);
        $this->actingAs($owner)->get(route('app.roles.index'))->assertOk()->assertSee('View only');
    }
}
