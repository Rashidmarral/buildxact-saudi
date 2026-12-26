<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Support\QuickActions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuickActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_gets_every_shortcut_and_the_layout_renders_them(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $qa = QuickActions::forUser($owner);
        $this->assertContains('i', array_column($qa['create'], 'key'));
        $this->assertContains('c', array_column($qa['go'], 'key'));

        $page = $this->actingAs($owner)->get(route('app.items.index'))->assertOk();
        $page->assertSee('id="quick-actions"', false)->assertSee('data-global-search', false)->assertSee('Quick create');
    }

    public function test_member_without_a_permission_is_not_offered_that_shortcut(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $member = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Sales only', 'slug' => 'sales-only', 'permissions' => ['invoices']]);
        $member->roles()->attach($role->id);

        $keys = array_column(QuickActions::forUser($member->fresh())['create'], 'key');
        $this->assertContains('i', $keys);       // invoices
        $this->assertNotContains('b', $keys);    // bills need purchases
        $this->assertNotContains('p', $keys);    // items need items
    }

    public function test_guests_get_nothing(): void
    {
        $this->assertSame(['create' => [], 'go' => []], QuickActions::forUser(null));
    }
}
