<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * RoleController was gated only by the 'members_roles' permission, and
 * validated() let through any catalog-valid permission key — so any user
 * holding 'members_roles' could grant a role (including their own) a
 * permission like 'settings' or 'accounting' they never held themselves,
 * which takes effect immediately for every user already assigned that
 * role. This exercises the fix: submitted permissions are now bounded by
 * the editor's own effectivePermissions(), unless the role already had
 * that permission before this edit (so an unrelated edit can't silently
 * strip a grant made by someone with more authority).
 */
class RolePermissionEscalationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
    }

    private function makeRole(Company $company, array $permissions): Role
    {
        return Role::create([
            'company_id' => $company->id, 'name' => 'Team Lead', 'slug' => 'team-lead-'.uniqid(),
            'permissions' => $permissions, 'is_system' => false,
        ]);
    }

    private function makeStaffWithRole(Company $company, Role $role): User
    {
        $user = User::factory()->create([
            'company_id' => $company->id, 'role' => 'staff', 'status' => 'active',
        ]);
        $user->roles()->attach($role);

        return $user;
    }

    public function test_an_editor_cannot_grant_a_role_a_permission_they_dont_hold_themselves(): void
    {
        $company = $this->makeCompany();
        $editorRole = $this->makeRole($company, ['members_roles', 'invoices']);
        $editor = $this->makeStaffWithRole($company, $editorRole);
        $targetRole = $this->makeRole($company, ['invoices']);

        $this->actingAs($editor)->put(route('app.roles.update', $targetRole), [
            'name' => 'Team Lead',
            'permissions' => ['invoices', 'settings', 'accounting'],
        ]);

        $targetRole->refresh();
        $this->assertSame(['invoices'], $targetRole->permissions);
    }

    public function test_an_editor_can_grant_a_role_a_permission_they_do_hold_themselves(): void
    {
        $company = $this->makeCompany();
        $editorRole = $this->makeRole($company, ['members_roles', 'invoices', 'quotations']);
        $editor = $this->makeStaffWithRole($company, $editorRole);
        $targetRole = $this->makeRole($company, ['invoices']);

        $this->actingAs($editor)->put(route('app.roles.update', $targetRole), [
            'name' => 'Team Lead',
            'permissions' => ['invoices', 'quotations'],
        ]);

        $targetRole->refresh();
        $this->assertEqualsCanonicalizing(['invoices', 'quotations'], $targetRole->permissions);
    }

    public function test_an_unrelated_edit_does_not_strip_a_permission_the_editor_lacks_but_the_role_already_had(): void
    {
        $company = $this->makeCompany();
        $editorRole = $this->makeRole($company, ['members_roles', 'invoices']);
        $editor = $this->makeStaffWithRole($company, $editorRole);
        // 'settings' was granted by someone with more authority than this editor.
        $targetRole = $this->makeRole($company, ['invoices', 'settings']);

        $this->actingAs($editor)->put(route('app.roles.update', $targetRole), [
            'name' => 'Senior Team Lead',
            'permissions' => ['invoices', 'settings'],
        ]);

        $targetRole->refresh();
        $this->assertSame('Senior Team Lead', $targetRole->name);
        $this->assertEqualsCanonicalizing(['invoices', 'settings'], $targetRole->permissions);
    }

    public function test_an_owner_is_unrestricted(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'owner', 'status' => 'active']);
        $targetRole = $this->makeRole($company, ['invoices']);

        $this->actingAs($owner)->put(route('app.roles.update', $targetRole), [
            'name' => 'Team Lead',
            'permissions' => ['invoices', 'settings', 'accounting'],
        ]);

        $targetRole->refresh();
        $this->assertEqualsCanonicalizing(['invoices', 'settings', 'accounting'], $targetRole->permissions);
    }

    public function test_creating_a_new_role_is_bounded_the_same_way(): void
    {
        $company = $this->makeCompany();
        $editorRole = $this->makeRole($company, ['members_roles', 'invoices']);
        $editor = $this->makeStaffWithRole($company, $editorRole);

        $this->actingAs($editor)->post(route('app.roles.store'), [
            'name' => 'New Role',
            'permissions' => ['invoices', 'settings'],
        ]);

        $created = Role::where('company_id', $company->id)->where('name', 'New Role')->first();
        $this->assertNotNull($created);
        $this->assertSame(['invoices'], $created->permissions);
    }
}
