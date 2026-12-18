<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BelowCostPasswordPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(array $company = []): array
    {
        $co = Company::create(['name' => 'Pol Co.', 'slug' => 'pol-'.uniqid(), 'status' => 'active', 'currency' => 'SAR'] + $company);
        Account::seedSystemAccounts($co->id);
        AccountMapping::seedDefaults($co->id);
        TaxRate::seedDefaults($co->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $co->id, 'status' => 'active', 'password' => Hash::make('Old-pass-1')]);
        $this->actingAs($owner);
        $client = Client::create(['company_id' => $co->id, 'client_code' => 'C-1', 'type' => 'company', 'name' => 'Buyer']);
        $item = Item::create(['company_id' => $co->id, 'name' => 'Widget', 'unit_price' => 100, 'purchase_price' => 80, 'vat_rate' => 15, 'is_active' => true]);

        return [$co, $owner, $client, $item];
    }

    private function invoice($client, $item, float $price)
    {
        return $this->post(route('app.invoices.store'), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => '2026-03-01', 'due_date' => '2026-03-31',
            'items' => [['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 15]],
        ]);
    }

    public function test_it_warns_but_saves_when_a_line_is_below_cost_and_the_setting_is_on(): void
    {
        [, , $client, $item] = $this->setUpAll(['warn_below_cost' => true]);

        $this->invoice($client, $item, 70)->assertSessionDoesntHaveErrors()->assertSessionHas('warning');
        $this->assertSame(1, Invoice::count());

        $this->invoice($client, $item, 90)->assertSessionMissing('warning');
    }

    public function test_it_stays_silent_when_the_setting_is_off(): void
    {
        [, , $client, $item] = $this->setUpAll();

        $this->invoice($client, $item, 10)->assertSessionMissing('warning');
    }

    public function test_an_overall_discount_counts_toward_the_check(): void
    {
        [, , $client, $item] = $this->setUpAll(['warn_below_cost' => true]);

        $this->post(route('app.invoices.store'), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => '2026-03-01', 'due_date' => '2026-03-31',
            'discount_type' => 'percentage', 'discount_value' => 30,
            'items' => [['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15]],
        ])->assertSessionHas('warning');
    }

    public function test_a_company_password_rule_is_enforced_when_changing_a_password(): void
    {
        [$co] = $this->setUpAll(['password_min_length' => 12, 'password_require_complexity' => true]);

        $this->put(route('app.settings.password'), ['current_password' => 'Old-pass-1', 'password' => 'Short1!a', 'password_confirmation' => 'Short1!a'])
            ->assertSessionHasErrors('password');

        $this->put(route('app.settings.password'), ['current_password' => 'Old-pass-1', 'password' => 'alllowercaseonlyhere', 'password_confirmation' => 'alllowercaseonlyhere'])
            ->assertSessionHasErrors('password');

        $this->put(route('app.settings.password'), ['current_password' => 'Old-pass-1', 'password' => 'Str0ng-Enough-Pass!', 'password_confirmation' => 'Str0ng-Enough-Pass!'])
            ->assertSessionDoesntHaveErrors();
    }

    public function test_changing_a_password_stamps_the_change_date(): void
    {
        [, $owner] = $this->setUpAll();
        $owner->forceFill(['password_changed_at' => now()->subYear()])->saveQuietly();

        $this->put(route('app.settings.password'), ['current_password' => 'Old-pass-1', 'password' => 'Another-pass-2', 'password_confirmation' => 'Another-pass-2'])
            ->assertSessionDoesntHaveErrors();

        $this->assertTrue($owner->fresh()->password_changed_at->isToday());
    }

    public function test_an_expired_password_sends_the_user_to_settings_until_it_is_changed(): void
    {
        [, $owner] = $this->setUpAll(['password_expiry_days' => 90]);
        $owner->forceFill(['password_changed_at' => now()->subDays(120)])->saveQuietly();
        $this->actingAs($owner->fresh()); // a user loaded from the database, as on a real request

        $this->get(route('app.dashboard'))->assertRedirect(route('app.settings.index').'#security');
        $this->get(route('app.settings.index'))->assertOk();

        $this->put(route('app.settings.password'), ['current_password' => 'Old-pass-1', 'password' => 'Fresh-pass-77', 'password_confirmation' => 'Fresh-pass-77'])
            ->assertSessionDoesntHaveErrors();
        $this->get(route('app.dashboard'))->assertOk();
    }

    public function test_switching_expiry_on_does_not_lock_out_someone_with_no_recorded_date(): void
    {
        [, $owner] = $this->setUpAll(['password_expiry_days' => 90]);

        $this->get(route('app.dashboard'))->assertOk();
        $this->assertNotNull($owner->fresh()->password_changed_at);
    }

    public function test_the_settings_can_be_saved_and_validated(): void
    {
        [$co] = $this->setUpAll();

        $this->put(route('app.settings.update'), ['name' => 'Pol Co.', 'password_min_length' => 4])->assertSessionHasErrors('password_min_length');
    }
}
