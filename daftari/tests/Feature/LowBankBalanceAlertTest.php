<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LowBankBalanceAlertTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);

        return [$c, $owner];
    }

    private function account(Company $c, array $x = []): BankAccount
    {
        return BankAccount::create($x + ['company_id' => $c->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'opening_balance' => 100, 'is_active' => true, 'min_balance' => 500]);
    }

    public function test_alerts_once_per_dip_and_rearms_after_recovery(): void
    {
        Notification::fake();
        [$c, $owner] = $this->setUpAll();
        $a = $this->account($c);

        $this->artisan('bank:check-low-balances')->assertSuccessful();
        Notification::assertSentToTimes($owner, \App\Notifications\GenericNotification::class, 1);
        $this->assertNotNull($a->fresh()->low_balance_notified_at);

        $this->artisan('bank:check-low-balances');
        Notification::assertSentToTimes($owner, \App\Notifications\GenericNotification::class, 1);   // still the same dip

        $a->update(['opening_balance' => 1000]);   // recovered
        $this->artisan('bank:check-low-balances');
        $this->assertNull($a->fresh()->low_balance_notified_at);

        $a->update(['opening_balance' => 50]);     // dips again
        $this->artisan('bank:check-low-balances');
        Notification::assertSentToTimes($owner, \App\Notifications\GenericNotification::class, 2);
    }

    public function test_personal_inactive_and_threshold_free_accounts_never_alert(): void
    {
        Notification::fake();
        [$c, $owner] = $this->setUpAll();
        $this->account($c, ['is_personal' => true, 'name' => 'Custody']);
        $this->account($c, ['is_active' => false, 'name' => 'Closed']);
        $this->account($c, ['min_balance' => null, 'name' => 'No limit']);

        $this->artisan('bank:check-low-balances')->assertSuccessful();
        Notification::assertNothingSent();
    }

    public function test_threshold_is_saved_from_the_form_and_change_rearms(): void
    {
        [$c, $owner] = $this->setUpAll();
        $a = $this->account($c, ['low_balance_notified_at' => now()]);
        $payload = ['name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'opening_balance' => 100];

        $this->actingAs($owner)->get(route('app.bank-accounts.edit', $a))->assertOk()->assertSee('Low balance alert');

        $this->actingAs($owner)->put(route('app.bank-accounts.update', $a), $payload + ['min_balance' => 500]);
        $this->assertNotNull($a->fresh()->low_balance_notified_at, 'an unrelated edit must not re-arm');

        $this->actingAs($owner)->put(route('app.bank-accounts.update', $a), $payload + ['min_balance' => 800]);
        $this->assertEquals(800, (float) $a->fresh()->min_balance);
        $this->assertNull($a->fresh()->low_balance_notified_at);
    }
}
