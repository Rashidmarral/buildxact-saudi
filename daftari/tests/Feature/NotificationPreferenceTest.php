<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Support\NotificationCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationPreferenceTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_defaults_are_bell_on_email_off(): void
    {
        $user = $this->user();
        $n = new GenericNotification('T', 'B', '/x', 'bell', 'alerts');

        $this->assertSame(['database'], $n->via($user));
        $this->assertSame('alerts', $n->toArray($user)['category']);
    }

    public function test_bell_can_be_turned_off_and_email_on(): void
    {
        $user = $this->user();
        $user->update(['notification_preferences' => ['alerts' => ['app' => false, 'email' => true]]]);
        $user = $user->fresh();
        $n = new GenericNotification('T', 'B', '/x', 'bell', 'alerts');

        $this->assertSame(['mail'], $n->via($user));

        $user->update(['notification_preferences' => ['alerts' => ['app' => true, 'email' => true]]]);
        $this->assertEqualsCanonicalizing(['database', 'mail'], $n->via($user->fresh()));

        $user->update(['notification_preferences' => ['alerts' => ['app' => false, 'email' => false]]]);
        $this->assertSame([], $n->via($user->fresh()));
    }

    public function test_other_categories_are_unaffected(): void
    {
        $user = $this->user();
        $user->update(['notification_preferences' => ['alerts' => ['app' => false, 'email' => false]]]);
        $n = new GenericNotification('T', 'B', '/x', 'bell', 'approvals');

        $this->assertSame(['database'], $n->via($user->fresh()));
    }

    public function test_page_saves_preferences_including_unticked_boxes(): void
    {
        $user = $this->user();

        $this->actingAs($user)->get(route('app.notification-preferences.edit'))->assertOk()->assertSee('Notification preferences');

        $this->actingAs($user)->put(route('app.notification-preferences.update'), [
            'prefs' => ['approvals' => ['email' => '1'], 'alerts' => ['app' => '1']],
        ])->assertRedirect(route('app.notification-preferences.edit'));

        $user = $user->fresh();
        $this->assertTrue($user->wantsNotification('approvals', 'email'));
        $this->assertFalse($user->wantsNotification('approvals', 'app'));
        $this->assertTrue($user->wantsNotification('alerts', 'app'));
        $this->assertFalse($user->wantsNotification('sales', 'app'));
        $this->assertCount(count(NotificationCategory::keys()), $user->notification_preferences);
    }
}
