<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Item;
use App\Models\Role;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CostVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function setup2(bool $restrict): array
    {
        $company = Company::create(['name' => 'C', 'slug' => 'c-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'restrict_cost_visibility' => $restrict]);
        Role::seedSystemRoles($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $sales = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $sales->roles()->attach(Role::where('company_id', $company->id)->where('slug', 'sales')->first());
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'item_type' => 'physical', 'unit_price' => 100, 'purchase_price' => 60, 'vat_rate' => 15, 'track_inventory' => true]);

        return [$company, $owner, $sales, $item];
    }

    public function test_everyone_sees_costs_while_the_setting_is_off(): void
    {
        [, , $sales, $item] = $this->setup2(false);

        $this->assertTrue($sales->canViewCosts());
        $this->actingAs($sales)->get(route('app.items.edit', $item))->assertSee('name="purchase_price"', false);
    }

    public function test_restricted_roles_lose_the_cost_field_and_cannot_overwrite_it(): void
    {
        [, $owner, $sales, $item] = $this->setup2(true);

        $this->assertFalse($sales->canViewCosts());
        $this->assertTrue($owner->canViewCosts());
        $this->actingAs($sales)->get(route('app.items.edit', $item))->assertOk()->assertDontSee('name="purchase_price"', false);

        $this->actingAs($sales)->put(route('app.items.update', $item), [
            'name' => 'Widget', 'item_type' => 'physical', 'unit_price' => 120, 'vat_rate' => 15, 'purchase_price' => 1,
        ]);
        $item->refresh();
        $this->assertEquals(120, $item->unit_price);
        $this->assertEquals(60, $item->purchase_price, 'cost untouched');
    }

    public function test_cost_reports_are_blocked_but_the_permission_or_owner_opens_them(): void
    {
        [$company, $owner, $sales] = $this->setup2(true);
        $sales->roles()->first()->update(['permissions' => array_merge($sales->roles()->first()->permissions, ['inventory', 'reports'])]);

        $this->actingAs($sales)->get(route('app.inventory.profitability'))->assertForbidden();
        $this->actingAs($sales)->get(route('app.inventory.valuation'))->assertForbidden();
        $this->actingAs($sales)->get(route('app.inventory.abc', ['basis' => 'stock']))->assertForbidden();
        $this->actingAs($sales)->get(route('app.inventory.abc'))->assertOk();
        $this->actingAs($sales)->get(route('app.inventory.slow-moving'))->assertOk()->assertDontSee('Value at cost');

        $this->actingAs($owner)->get(route('app.inventory.profitability'))->assertOk();

        $sales->roles()->first()->update(['permissions' => array_merge($sales->roles()->first()->fresh()->permissions, ['view_costs'])]);
        $this->actingAs($sales->fresh())->get(route('app.inventory.profitability'))->assertOk();
    }

    public function test_the_permission_exists_in_the_catalog(): void
    {
        $this->assertArrayHasKey('view_costs', Permissions::catalog());
    }
}
