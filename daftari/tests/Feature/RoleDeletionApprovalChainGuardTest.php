<?php

namespace Tests\Feature;

use App\Models\ApprovalChainStep;
use App\Models\ApprovalProgress;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * RoleController::destroy() deleted any non-system role unconditionally.
 * But approval_chain_steps.role_id cascade-deletes with the role (silently
 * removing that tier from the chain for every future document), and
 * approval_progresses.role_id nulls on delete (permanently stranding any
 * document mid-approval on that role's step, since canActOn() requires
 * role_id !== null — only the owner could ever act on it again). Both are
 * now blocked at the controller.
 */
class RoleDeletionApprovalChainGuardTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        return Company::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['company_id' => $company->id, 'role' => 'owner', 'status' => 'active']);
    }

    private function makeRole(Company $company, string $name = 'Manager'): Role
    {
        return Role::create([
            'company_id' => $company->id, 'name' => $name, 'slug' => \Illuminate\Support\Str::slug($name).'-'.uniqid(),
            'permissions' => ['purchases'], 'is_system' => false,
        ]);
    }

    public function test_a_role_used_in_an_approval_chain_step_cannot_be_deleted(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $role = $this->makeRole($company);
        ApprovalChainStep::create([
            'company_id' => $company->id, 'document_type' => 'purchase_order',
            'step_number' => 1, 'role_id' => $role->id, 'min_amount' => 5000,
        ]);

        $response = $this->actingAs($owner)->delete(route('app.roles.destroy', $role));

        $response->assertSessionHasErrors('role');
        $this->assertDatabaseHas('roles', ['id' => $role->id]);
        $this->assertDatabaseHas('approval_chain_steps', ['role_id' => $role->id]);
    }

    private function makePurchaseOrder(Company $company): PurchaseOrder
    {
        $supplier = Supplier::create(['company_id' => $company->id, 'type' => 'company', 'name' => 'Supplier Co']);

        return PurchaseOrder::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'po_number' => 'PO-'.uniqid(),
            'order_date' => now()->toDateString(), 'status' => 'draft',
            'subtotal' => 10000, 'vat_total' => 1500, 'total' => 11500,
        ]);
    }

    public function test_a_role_with_a_pending_approval_against_it_cannot_be_deleted(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $role = $this->makeRole($company);
        $po = $this->makePurchaseOrder($company);
        ApprovalProgress::create([
            'company_id' => $company->id, 'approvable_type' => PurchaseOrder::class, 'approvable_id' => $po->id,
            'step_number' => 1, 'role_id' => $role->id, 'role_name' => $role->name,
            'min_amount' => 5000, 'status' => 'pending',
        ]);

        $response = $this->actingAs($owner)->delete(route('app.roles.destroy', $role));

        $response->assertSessionHasErrors('role');
        $this->assertDatabaseHas('roles', ['id' => $role->id]);
        $this->assertSame('pending', ApprovalProgress::where('role_id', $role->id)->first()->status);
    }

    public function test_a_role_with_only_a_resolved_approval_history_can_still_be_deleted(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $role = $this->makeRole($company);
        $po = $this->makePurchaseOrder($company);
        ApprovalProgress::create([
            'company_id' => $company->id, 'approvable_type' => PurchaseOrder::class, 'approvable_id' => $po->id,
            'step_number' => 1, 'role_id' => $role->id, 'role_name' => $role->name,
            'min_amount' => 5000, 'status' => 'approved', 'approved_by' => $owner->id, 'approved_at' => now(),
        ]);

        $response = $this->actingAs($owner)->delete(route('app.roles.destroy', $role));

        $response->assertSessionDoesntHaveErrors();
        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }

    public function test_a_role_unrelated_to_any_approval_chain_is_still_deletable(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $role = $this->makeRole($company);

        $response = $this->actingAs($owner)->delete(route('app.roles.destroy', $role));

        $response->assertSessionDoesntHaveErrors();
        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }
}
