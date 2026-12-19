<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentTermsSwitchTest extends TestCase
{
    use RefreshDatabase;

    private function owner(bool $show): User
    {
        $company = Company::create(['name' => 'PT Co.', 'slug' => 'pt-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'show_payment_terms' => $show]);
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true]);
        Subscription::create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_the_payment_terms_selector_is_hidden_by_default_but_the_due_date_stays(): void
    {
        $html = $this->actingAs($this->owner(false))->get(route('app.invoices.create'))->assertOk()->getContent();

        $this->assertStringNotContainsString('<select id="payment-terms"', $html);
        $this->assertStringNotContainsString('Net 45', $html);
        $this->assertStringContainsString('id="due-date"', $html);
        // The script still has the element it wires up.
        $this->assertStringContainsString('id="payment-terms"', $html);
    }

    public function test_the_selector_shows_when_the_company_enables_it(): void
    {
        $html = $this->actingAs($this->owner(true))->get(route('app.invoices.create'))->assertOk()->getContent();

        $this->assertStringContainsString('<select id="payment-terms"', $html);
        $this->assertStringContainsString('Net 45', $html);
    }

    public function test_the_setting_can_be_saved_from_settings(): void
    {
        $owner = $this->owner(false);
        $this->actingAs($owner)->get(route('app.settings.index'))->assertOk()->assertSee('Payment terms');

        $this->actingAs($owner)->put(route('app.settings.update'), [
            'name' => 'PT Co.', 'invoice_prefix' => 'INV', 'primary_customer_type' => 'b2b', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up', 'show_payment_terms' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $owner->company->fresh()->show_payment_terms);
    }
}
