<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanySecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function company(array $attrs = []): Company
    {
        return Company::create(array_merge(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR'], $attrs));
    }

    private function user(Company $company, string $role = 'owner'): User
    {
        $user = User::factory()->create(['role' => $role, 'company_id' => $company->id, 'status' => 'active']);
        if ($role !== 'owner') {
            $roleModel = \App\Models\Role::create(['company_id' => $company->id, 'name' => 'Staff', 'slug' => 'staff-'.uniqid(), 'permissions' => ['dashboard', 'settings']]);
            $user->roles()->attach($roleModel->id);
        }

        return $user->fresh();
    }

    public function test_nothing_changes_by_default(): void
    {
        $company = $this->company();
        $user = $this->user($company);

        $this->actingAs($user)->get(route('app.dashboard'))->assertOk();
    }

    public function test_owner_without_two_factor_is_sent_to_setup_after_grace_period(): void
    {
        $company = $this->company(['require_two_factor' => 'owner', 'two_factor_enforce_from' => now()->subMinute()]);
        $owner = $this->user($company);

        $this->actingAs($owner)->get(route('app.dashboard'))->assertRedirect(route('app.settings.two-factor'));
        $this->actingAs($owner)->get(route('app.settings.two-factor'))->assertOk();
    }

    public function test_grace_period_and_scope_are_respected(): void
    {
        $inGrace = $this->company(['require_two_factor' => 'all', 'two_factor_enforce_from' => now()->addDays(3)]);
        $this->actingAs($this->user($inGrace))->get(route('app.dashboard'))->assertOk();

        $ownersOnly = $this->company(['require_two_factor' => 'owner', 'two_factor_enforce_from' => now()->subDay()]);
        $this->user($ownersOnly);
        $staff = $this->user($ownersOnly, 'accountant');
        $this->actingAs($staff)->get(route('app.dashboard'))->assertOk();

        $everyone = $this->company(['require_two_factor' => 'all', 'two_factor_enforce_from' => now()->subDay()]);
        $this->actingAs($this->user($everyone, 'accountant'))->get(route('app.dashboard'))->assertRedirect(route('app.settings.two-factor'));
    }

    public function test_user_with_two_factor_is_not_redirected(): void
    {
        $company = $this->company(['require_two_factor' => 'all', 'two_factor_enforce_from' => now()->subDay()]);
        $user = $this->user($company);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();

        $this->actingAs($user)->get(route('app.dashboard'))->assertOk();
    }

    public function test_idle_timeout_signs_the_user_out(): void
    {
        $company = $this->company(['idle_timeout_minutes' => 10]);
        $user = $this->user($company);

        $this->actingAs($user)->withSession(['last_activity_at' => time() - 3000])
            ->get(route('app.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($user)->withSession(['last_activity_at' => time() - 60])
            ->get(route('app.dashboard'))->assertOk();
    }

    public function test_only_the_owner_can_change_the_policy_and_switching_on_starts_a_grace_period(): void
    {
        $company = $this->company();
        $owner = $this->user($company);
        $accountant = $this->user($company, 'accountant');

        $base = ['name' => 'Co', 'invoice_prefix' => 'INV', 'primary_customer_type' => 'b2b', 'negative_number_format' => 'minus', 'rounding_mode' => \App\Models\Company::ROUNDING_MODES[0] ?? 'none'];

        $this->actingAs($accountant)->put(route('app.settings.update'), $base + ['require_two_factor' => 'all', 'idle_timeout_minutes' => 15]);
        $this->assertNull($company->fresh()->require_two_factor);
        $this->assertNull($company->fresh()->idle_timeout_minutes);

        $this->actingAs($owner)->put(route('app.settings.update'), $base + ['require_two_factor' => 'all', 'two_factor_grace_days' => 5, 'idle_timeout_minutes' => 15])->assertSessionHasNoErrors();
        $fresh = $company->fresh();
        $this->assertSame('all', $fresh->require_two_factor);
        $this->assertSame(15, $fresh->idle_timeout_minutes);
        $this->assertTrue($fresh->two_factor_enforce_from->isFuture());

        $this->actingAs($owner)->put(route('app.settings.update'), $base + ['require_two_factor' => '']);
        $this->assertNull($company->fresh()->require_two_factor);
        $this->assertNull($company->fresh()->two_factor_enforce_from);
    }
}
