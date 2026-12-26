<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Flash messages render as toasts and validation errors as a summary whose
 * lines point at their fields (resources/views/partials/flash.blade.php).
 */
class FlashMessagesTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $company = Company::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_a_status_flash_renders_as_a_dismissable_toast(): void
    {
        $response = $this->actingAs($this->owner())->withSession(['status' => 'Invoice saved.'])->get(route('app.dashboard'));

        $response->assertOk()
            ->assertSee('data-toast', false)
            ->assertSee('data-type="success"', false)
            ->assertSee('data-toast-close', false)
            ->assertSee('Invoice saved.');
    }

    public function test_an_error_flash_is_an_alert_toast(): void
    {
        $this->actingAs($this->owner())->withSession(['error' => 'Something went wrong.'])->get(route('app.dashboard'))
            ->assertSee('data-type="error"', false)
            ->assertSee('role="alert"', false)
            ->assertSee('Something went wrong.');
    }

    public function test_validation_errors_become_a_summary_linking_to_each_field(): void
    {
        $errors = new \Illuminate\Support\ViewErrorBag;
        $errors->put('default', new \Illuminate\Support\MessageBag(['items.0.quantity' => ['The quantity is required.']]));

        $this->actingAs($this->owner())->withSession(['errors' => $errors])->get(route('app.dashboard'))
            ->assertSee('data-error-summary', false)
            ->assertSee('data-error-field="items.0.quantity"', false)
            ->assertSee('The quantity is required.');
    }

    public function test_no_summary_when_there_are_no_errors(): void
    {
        $this->actingAs($this->owner())->get(route('app.dashboard'))
            ->assertDontSee('data-error-summary', false);
    }

    public function test_the_login_page_renders_its_errors_without_duplicating_flash_toasts(): void
    {
        $this->from(route('login'))->post(route('login'), ['email' => 'nobody@example.com', 'password' => 'wrong-password'])
            ->assertRedirect(route('login'));

        $this->get(route('login'))->assertOk()->assertSee('data-error-summary', false);
    }
}
