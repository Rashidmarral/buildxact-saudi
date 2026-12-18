<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchRestrictedUserTest extends TestCase
{
    use RefreshDatabase;

    private function boot(): array
    {
        $co = Company::create(['name' => 'Br Co.', 'slug' => 'br-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($co->id);
        AccountMapping::seedDefaults($co->id);
        TaxRate::seedDefaults($co->id);
        $riyadh = Branch::create(['company_id' => $co->id, 'code' => 'RUH', 'name' => 'Riyadh']);
        $jeddah = Branch::create(['company_id' => $co->id, 'code' => 'JED', 'name' => 'Jeddah']);
        $co->update(['default_branch_id' => $riyadh->id]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $co->id, 'status' => 'active']);
        $role = Role::create(['company_id' => $co->id, 'name' => 'Sales', 'slug' => 'sales-'.uniqid(), 'permissions' => ['invoices', 'clients', 'dashboard']]);
        $clerk = User::factory()->create(['role' => 'staff', 'company_id' => $co->id, 'status' => 'active', 'branch_id' => $jeddah->id]);
        $clerk->roles()->attach($role->id);
        $client = Client::create(['company_id' => $co->id, 'client_code' => 'C-1', 'type' => 'company', 'name' => 'Buyer']);
        $mk = fn ($branch, $no) => Invoice::create(['company_id' => $co->id, 'client_id' => $client->id, 'branch_id' => $branch->id, 'invoice_number' => $no, 'status' => 'draft', 'type' => 'standard', 'issue_date' => '2026-03-01', 'due_date' => '2026-03-31', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'currency' => 'SAR']);

        return [$co, $owner, $clerk, $riyadh, $jeddah, $client, $mk($riyadh, 'INV-RUH-1'), $mk($jeddah, 'INV-JED-1')];
    }

    public function test_a_branch_user_sees_only_their_branchs_invoices(): void
    {
        [, , $clerk, , , , $ruh, $jed] = $this->boot();
        $this->actingAs($clerk);

        $this->get(route('app.invoices.index'))->assertOk()->assertSee('INV-JED-1')->assertDontSee('INV-RUH-1');
        $this->get(route('app.invoices.show', $jed))->assertOk();
        $this->get(route('app.invoices.show', $ruh))->assertNotFound();
    }

    public function test_the_owner_and_background_jobs_see_every_branch(): void
    {
        [, $owner] = $this->boot();

        $this->assertSame(2, Invoice::count()); // no signed-in user

        $this->actingAs($owner)->get(route('app.invoices.index'))->assertSee('INV-JED-1')->assertSee('INV-RUH-1');
    }

    public function test_a_branch_user_files_new_invoices_under_their_own_branch(): void
    {
        [, , $clerk, , $jeddah, $client] = $this->boot();
        $this->actingAs($clerk);

        $this->post(route('app.invoices.store'), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => '2026-03-02', 'due_date' => '2026-04-01',
            'items' => [['description' => 'Work', 'quantity' => 1, 'unit_price' => 50, 'vat_rate' => 15]],
        ])->assertSessionDoesntHaveErrors();

        $new = Invoice::whereDate('issue_date', '2026-03-02')->firstOrFail();
        $this->assertSame($jeddah->id, $new->branch_id);
    }

    public function test_the_owner_can_set_and_clear_a_members_branch(): void
    {
        [$co, $owner, $clerk, $riyadh] = $this->boot();
        $this->actingAs($owner);

        $this->put(route('app.team.branch', $clerk), ['branch_id' => $riyadh->id])->assertSessionDoesntHaveErrors();
        $this->assertSame($riyadh->id, $clerk->fresh()->branch_id);

        $this->put(route('app.team.branch', $clerk), ['branch_id' => ''])->assertSessionDoesntHaveErrors();
        $this->assertNull($clerk->fresh()->branch_id);

        $this->get(route('app.team.index'))->assertOk()->assertSee('All branches')->assertSee('Riyadh');
    }

    public function test_an_owner_cannot_be_restricted_and_another_companys_branch_is_refused(): void
    {
        [$co, $owner, $clerk] = $this->boot();
        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = Branch::create(['company_id' => $other->id, 'code' => 'X', 'name' => 'Foreign']);
        $this->actingAs($owner);

        $this->put(route('app.team.branch', $owner), ['branch_id' => Branch::where('code', 'RUH')->value('id')])->assertStatus(422);
        $this->put(route('app.team.branch', $clerk), ['branch_id' => $foreign->id])->assertSessionHasErrors('branch_id');
    }

    public function test_an_invite_can_carry_a_branch(): void
    {
        [, $owner, , $riyadh] = $this->boot();
        $this->actingAs($owner);

        $this->post(route('app.team.store'), ['name' => 'New Clerk', 'email' => 'clerk@example.com', 'role' => 'staff', 'branch_id' => $riyadh->id])->assertSessionDoesntHaveErrors();

        $this->assertSame($riyadh->id, User::where('email', 'clerk@example.com')->value('branch_id'));
    }
}
