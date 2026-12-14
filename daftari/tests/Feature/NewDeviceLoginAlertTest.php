<?php

namespace Tests\Feature;

use App\Mail\NewDeviceLoginMail;
use App\Models\Company;
use App\Models\KnownDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NewDeviceLoginAlertTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME_WIN = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
    private const SAFARI_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    private function user(bool $alert): User
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'new_device_alert' => $alert]);

        return User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active', 'email' => 'u@example.com', 'password' => bcrypt('secret-pass-1')]);
    }

    private function login(User $u, string $ua)
    {
        $this->post('/logout');

        return $this->withHeaders(['User-Agent' => $ua])->post('/login', ['email' => $u->email, 'password' => 'secret-pass-1']);
    }

    public function test_first_login_is_baseline_second_new_device_alerts_same_device_does_not(): void
    {
        Mail::fake();
        $u = $this->user(true);

        $this->login($u, self::CHROME_WIN);
        $this->assertSame(1, KnownDevice::where('user_id', $u->id)->count());
        Mail::assertNothingQueued();

        $this->login($u, self::CHROME_WIN);   // same device
        Mail::assertNothingQueued();

        $this->login($u, self::SAFARI_IPHONE); // new device
        Mail::assertQueued(NewDeviceLoginMail::class, 1);
        $this->assertSame(2, KnownDevice::where('user_id', $u->id)->count());
        $this->assertSame(1, $u->notifications()->count());

        $this->login($u, self::SAFARI_IPHONE); // now known
        Mail::assertQueued(NewDeviceLoginMail::class, 1);
    }

    public function test_off_by_default_records_nothing(): void
    {
        Mail::fake();
        $u = $this->user(false);
        $this->login($u, self::CHROME_WIN);
        $this->login($u, self::SAFARI_IPHONE);
        $this->assertSame(0, KnownDevice::count());
        Mail::assertNothingQueued();
    }

    public function test_mail_renders(): void
    {
        $u = $this->user(true);
        $html = (new NewDeviceLoginMail($u->load('company'), 'Chrome on Windows', '203.0.113.9', now()))->render();
        $this->assertStringContainsString('Chrome on Windows', $html);
        $this->assertStringContainsString('203.0.113.9', $html);
    }
}
