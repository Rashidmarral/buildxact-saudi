<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\ApprovalDelegation;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalDelegationTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'A Co.', 'slug' => 'a-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $approverRole = Role::create(['company_id' => $company->id, 'name' => 'Approver', 'slug' => 'approver', 'permissions' => ['approvals', 'purchases']]);
        $plainRole = Role::create(['company_id' => $company->id, 'name' => 'Clerk', 'slug' => 'clerk', 'permissions' => ['purchases']]);
        $approver = User::factory()->create(['role' => 'staff', 'company_id' => $company->id, 'status' => 'active']);
        $approver->roles()->attach($approverRole);
        $clerk = User::factory()->create(['role' => 'staff', 'company_id' => $company->id, 'status' => 'active']);
        $clerk->roles()->attach($plainRole);

        return [$company, $owner, $approver->fresh(), $clerk->fresh()];
    }

    private function delegate(User $by, User $to, string $from = 'today', string $until = '+7 days')
    {
        return $this->actingAs($by)->post(route('app.approval-delegations.store'), [
            'delegate_id' => $to->id, 'starts_on' => now()->modify($from)->toDateString(), 'ends_on' => now()->modify($until)->toDateString(),
        ]);
    }

    public function test_a_delegate_gains_approval_rights_only_while_the_delegation_runs(): void
    {
        [, , $approver, $clerk] = $this->setUpAll();
        $this->assertFalse($clerk->hasPermission('approvals'));

        $this->delegate($approver, $clerk)->assertSessionHasNoErrors();
        $this->assertTrue($clerk->fresh()->hasPermission('approvals'));
        $this->assertFalse($clerk->fresh()->hasPermission('settings')); // only approving is shared

        ApprovalDelegation::query()->update(['starts_on' => now()->subDays(10), 'ends_on' => now()->subDay()]);
        $this->assertFalse($clerk->fresh()->hasPermission('approvals'));

        ApprovalDelegation::query()->update(['starts_on' => now()->addDays(2), 'ends_on' => now()->addDays(9)]);
        $this->assertFalse($clerk->fresh()->hasPermission('approvals'));
    }

    public function test_the_delegate_can_actually_approve_a_bill(): void
    {
        [$company, , $approver, $clerk] = $this->setUpAll();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'S']);
        $bill = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'pending_approval', 'bill_date' => now(), 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'created_by' => $approver->id]);

        $this->actingAs($clerk)->post(route('app.bills.approve', $bill))->assertForbidden();
        $this->delegate($approver, $clerk);
        $this->assertNotSame(403, $this->actingAs($clerk->fresh())->post(route('app.bills.approve', $bill))->status());
        $this->assertNotSame('pending_approval', $bill->fresh()->status);
    }

    public function test_delegation_rules(): void
    {
        [, $owner, $approver, $clerk] = $this->setUpAll();

        // a person without approval rights cannot delegate, and a delegate cannot re-delegate
        $this->actingAs($clerk)->get(route('app.approval-delegations.index'))->assertForbidden();
        $this->delegate($approver, $clerk);
        $this->actingAs($clerk->fresh())->get(route('app.approval-delegations.index'))->assertForbidden();

        // not to yourself, no past end date, no more than 180 days
        $this->delegate($approver, $approver)->assertSessionHasErrors('delegate_id');
        $this->delegate($approver, $clerk, '-10 days', '-2 days')->assertSessionHasErrors('ends_on');
        $this->delegate($approver, $clerk, 'today', '+200 days')->assertSessionHasErrors('ends_on');

        // owners can set one up for an approver; non-owners only for themselves
        $this->actingAs($owner)->post(route('app.approval-delegations.store'), ['delegator_id' => $approver->id, 'delegate_id' => $owner->id, 'starts_on' => now()->toDateString(), 'ends_on' => now()->addDays(3)->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(2, ApprovalDelegation::count());
        $this->actingAs($owner)->post(route('app.approval-delegations.store'), ['delegator_id' => $clerk->id, 'delegate_id' => $approver->id, 'starts_on' => now()->toDateString(), 'ends_on' => now()->addDays(3)->toDateString()])->assertSessionHasErrors('delegator_id');
    }

    public function test_only_the_delegator_or_an_owner_can_end_a_delegation(): void
    {
        [, $owner, $approver, $clerk] = $this->setUpAll();
        $this->delegate($approver, $clerk);
        $delegation = ApprovalDelegation::firstOrFail();

        $this->actingAs($clerk->fresh())->delete(route('app.approval-delegations.destroy', $delegation))->assertForbidden();
        $this->actingAs($approver)->delete(route('app.approval-delegations.destroy', $delegation))->assertSessionHasNoErrors();
        $this->assertSame(0, ApprovalDelegation::count());
        $this->assertFalse($clerk->fresh()->hasPermission('approvals'));
    }

    public function test_other_companies_cannot_be_delegated_to(): void
    {
        [, , $approver] = $this->setUpAll();
        [, , , $foreign] = $this->setUpAll();
        $this->delegate($approver, $foreign)->assertSessionHasErrors('delegate_id');
    }
}
