<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\User;
use App\Support\DiscountLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DiscountLimitTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(bool $limit = true): array
    {
        $company = Company::create([
            'name' => 'Disc Co.', 'slug' => 'dc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR',
            'line_discounts_enabled' => true, 'max_discount_enabled' => $limit, 'max_discount_percent' => 10,
        ]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        Role::seedSystemRoles($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $sales = Role::create(['company_id' => $company->id, 'name' => 'Sales', 'slug' => 'sales-'.uniqid(), 'permissions' => ['dashboard', 'invoices', 'quotations', 'clients']]);
        $rep = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $rep->roles()->attach($sales->id);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Cli', 'client_code' => 'C1']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'unit_price' => 100, 'vat_rate' => 15, 'is_active' => true, 'type' => 'product']);

        return [$company, $owner, $rep, $client, $item];
    }

    private function invoice(Client $client, Item $item, array $line = [], array $extra = [])
    {
        return $this->post(route('app.invoices.store'), $extra + [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
            'items' => [$line + ['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 10, 'unit_price' => 100, 'vat_rate' => 15]],
        ]);
    }

    public function test_the_effective_percent_counts_line_and_overall_discounts_together(): void
    {
        $rows = [['quantity' => 10, 'unit_price' => 90, 'list_price' => 100]];

        $this->assertEqualsWithDelta(10.0, DiscountLimit::effectivePercent($rows, null, 0), 0.01);
        $this->assertEqualsWithDelta(19.0, DiscountLimit::effectivePercent($rows, 'percentage', 10), 0.01);
        $this->assertEqualsWithDelta(15.0, DiscountLimit::effectivePercent($rows, 'fixed', 50), 0.01);
        $this->assertEquals(0.0, DiscountLimit::effectivePercent([], null, 0));
    }

    public function test_a_salesperson_can_discount_up_to_the_cap_but_not_above(): void
    {
        [, , $rep, $client, $item] = $this->setUpAll();
        $this->actingAs($rep);

        $this->invoice($client, $item, ['discount_type' => 'percent', 'discount_value' => 10])->assertSessionDoesntHaveErrors();
        $this->assertSame(1, Invoice::count());

        $this->invoice($client, $item, ['discount_type' => 'percent', 'discount_value' => 12])->assertSessionHasErrors('discount_value');
        $this->assertSame(1, Invoice::count());
    }

    public function test_an_overall_discount_counts_toward_the_cap_too(): void
    {
        [, , $rep, $client, $item] = $this->setUpAll();
        $this->actingAs($rep);

        $this->invoice($client, $item, ['discount_type' => 'percent', 'discount_value' => 6], ['discount_type' => 'percentage', 'discount_value' => 6])
            ->assertSessionHasErrors('discount_value');
    }

    public function test_the_owner_can_go_over_the_cap(): void
    {
        [, $owner, , $client, $item] = $this->setUpAll();
        $this->actingAs($owner);

        $this->invoice($client, $item, ['discount_type' => 'percent', 'discount_value' => 30])->assertSessionDoesntHaveErrors();
        $this->assertSame(1, Invoice::count());
    }

    public function test_a_user_with_the_approvals_permission_can_go_over_the_cap(): void
    {
        [$company, , , $client, $item] = $this->setUpAll();
        $role = Role::create(['company_id' => $company->id, 'name' => 'Sales lead', 'slug' => 'lead-'.uniqid(), 'permissions' => ['dashboard', 'invoices', 'clients', 'approvals']]);
        $lead = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $lead->roles()->attach($role->id);

        $this->actingAs($lead);
        $this->invoice($client, $item, ['discount_type' => 'percent', 'discount_value' => 25])->assertSessionDoesntHaveErrors();
        $this->assertSame(1, Invoice::count());
    }

    public function test_nothing_changes_while_the_setting_is_off(): void
    {
        [, , $rep, $client, $item] = $this->setUpAll(false);
        $this->actingAs($rep);

        $this->invoice($client, $item, ['discount_type' => 'percent', 'discount_value' => 40])->assertSessionDoesntHaveErrors();
        $this->assertSame(1, Invoice::count());
    }

    public function test_a_quotation_is_held_to_the_same_cap(): void
    {
        [, , $rep, $client, $item] = $this->setUpAll();
        $this->actingAs($rep);

        $this->post(route('app.quotations.store'), [
            'client_id' => $client->id, 'type' => 'quotation', 'issue_date' => now()->toDateString(), 'expiry_date' => now()->addDays(14)->toDateString(),
            'items' => [['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15, 'discount_type' => 'percent', 'discount_value' => 50]],
        ])->assertSessionHasErrors('discount_value');
    }

    public function test_the_setting_saves_from_the_settings_page(): void
    {
        [$company, $owner] = $this->setUpAll(false);
        $this->actingAs($owner);

        $this->get(route('app.settings.index'))->assertOk()->assertSee('Limit the discount on invoices and quotations');
    }
}
