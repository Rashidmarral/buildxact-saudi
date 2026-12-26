<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_everything_shows_by_default(): void
    {
        $page = $this->actingAs($this->owner())->get(route('app.dashboard'))->assertOk();
        $this->assertSame([], $page->viewData('hiddenSections'));
        $page->assertSee('Customize dashboard');
    }

    public function test_unticked_sections_are_stored_and_hidden_for_that_user_only(): void
    {
        $a = $this->owner();
        $b = User::factory()->create(['role' => 'owner', 'company_id' => $a->company_id, 'status' => 'active']);

        $this->actingAs($a)->post(route('app.dashboard.preferences'), ['visible' => ['stats', 'aging']])->assertRedirect(route('app.dashboard'));

        $hidden = $a->fresh()->dashboard_hidden;
        $this->assertContains('top_customers', $hidden);
        $this->assertNotContains('stats', $hidden);

        $html = $this->actingAs($a->fresh())->get(route('app.dashboard'))->getContent();
        $this->assertMatchesRegularExpression('/class="\s*hidden\s+rounded-2xl[^"]*"[^>]*>\s*<h2[^>]*>Top Customers/s', $html);
        $this->assertDoesNotMatchRegularExpression('/class="\s*hidden\s+rounded-2xl[^"]*"[^>]*>\s*<h2[^>]*>Receivables Aging/s', $html);
        $this->assertSame([], $this->actingAs($b->fresh())->get(route('app.dashboard'))->viewData('hiddenSections'));
    }

    public function test_ticking_everything_clears_the_preference_and_bad_keys_are_rejected(): void
    {
        $u = $this->owner();
        $this->actingAs($u)->post(route('app.dashboard.preferences'), ['visible' => ['stats']]);
        $this->assertNotNull($u->fresh()->dashboard_hidden);

        $this->actingAs($u->fresh())->post(route('app.dashboard.preferences'), ['visible' => array_keys(\App\Http\Controllers\User\DashboardController::SECTIONS)]);
        $this->assertNull($u->fresh()->dashboard_hidden);

        $this->actingAs($u->fresh())->post(route('app.dashboard.preferences'), ['visible' => ['nope']])->assertSessionHasErrors('visible.0');
    }
}
