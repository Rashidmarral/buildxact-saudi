<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\User;
use App\Rules\NotKnownLeakedPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * New Saudi companies are dated in Asia/Riyadh (not UTC), a company can set
 * its own timezone, and signup rejects trivially weak or breached passwords.
 */
class DefaultTimezoneAndSignupPasswordTest extends TestCase
{
    use RefreshDatabase;

    private function signup(array $overrides = [])
    {
        Plan::create(['name' => 'Starter', 'slug' => 'starter-'.uniqid(), 'price_monthly' => 99, 'price_yearly' => 990, 'is_active' => true, 'sort_order' => 1]);

        return $this->post(route('register'), array_merge([
            'first_name' => 'Ahmed', 'last_name' => 'Al-Saud', 'email' => 'ahmed'.uniqid().'@example.com',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'phone' => '0512345678',
            'job_title' => 'owner_ceo', 'company_name' => 'Al-Nour Trading', 'organization_size' => '11-50',
            'industry' => 'retail_trading', 'vat_number' => '300012345600003', 'primary_customer_type' => 'b2b',
        ], $overrides));
    }

    public function test_a_new_company_defaults_to_the_riyadh_timezone(): void
    {
        $this->signup()->assertSessionDoesntHaveErrors();

        $this->assertSame('Asia/Riyadh', Company::firstOrFail()->timezone);
    }

    public function test_a_platform_default_timezone_still_wins(): void
    {
        Setting::set('general_default_timezone', 'Asia/Dubai');

        $this->signup()->assertSessionDoesntHaveErrors();

        $this->assertSame('Asia/Dubai', Company::firstOrFail()->timezone);
    }

    private function ownerOf(?string $timezone): User
    {
        $company = Company::create(['name' => 'TZ Co.', 'slug' => 'tz-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'timezone' => $timezone]);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function settingsPayload(Company $company, array $extra = []): array
    {
        return array_merge([
            'name' => $company->name, 'invoice_prefix' => 'INV', 'primary_customer_type' => 'b2b',
            'negative_number_format' => 'minus', 'rounding_mode' => 'half_up',
        ], $extra);
    }

    public function test_the_company_settings_page_saves_a_timezone(): void
    {
        $owner = $this->ownerOf('UTC');
        $company = $owner->company;

        $this->actingAs($owner)->put(route('app.settings.update'), $this->settingsPayload($company, ['timezone' => 'Asia/Riyadh']))
            ->assertSessionDoesntHaveErrors();
        $this->assertSame('Asia/Riyadh', $company->fresh()->timezone);

        $this->actingAs($owner)->put(route('app.settings.update'), $this->settingsPayload($company, ['timezone' => 'Mars/Olympus']))
            ->assertSessionHasErrors('timezone');
        $this->assertSame('Asia/Riyadh', $company->fresh()->timezone);
    }

    public function test_a_company_on_utc_sees_the_notice_and_a_riyadh_company_does_not(): void
    {
        $this->actingAs($this->ownerOf('UTC'))->get(route('app.settings.index'))
            ->assertOk()->assertSee('Your company is on UTC');

        $this->actingAs($this->ownerOf('Asia/Riyadh'))->get(route('app.settings.index'))
            ->assertOk()->assertDontSee('Your company is on UTC');
    }

    public function test_signup_rejects_a_password_without_a_letter_or_without_a_number(): void
    {
        $this->signup(['password' => '12345678', 'password_confirmation' => '12345678'])->assertSessionHasErrors('password');
        $this->signup(['password' => 'abcdefghij', 'password_confirmation' => 'abcdefghij'])->assertSessionHasErrors('password');
        $this->assertSame(0, Company::count());

        $this->signup()->assertSessionDoesntHaveErrors();
        $this->assertSame(1, Company::count());
    }

    private function leakCheck(string $password): bool
    {
        config(['daftari.check_leaked_passwords' => true]);

        return Validator::make(['p' => $password], ['p' => [new NotKnownLeakedPassword]])->passes();
    }

    public function test_a_password_found_in_the_breach_list_is_rejected(): void
    {
        $hash = strtoupper(sha1('Summer2020'));
        Http::fake(['api.pwnedpasswords.com/*' => Http::response("0123456789ABCDEF0123456789ABCDEF012:0\n".substr($hash, 5).":4521\nFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFF:2", 200)]);

        $this->assertFalse($this->leakCheck('Summer2020'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/range/'.substr($hash, 0, 5)));
    }

    public function test_a_padding_row_with_a_zero_count_is_not_a_match(): void
    {
        $hash = strtoupper(sha1('Quiet-Purple-91'));
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(substr($hash, 5).":0\n", 200)]);

        $this->assertTrue($this->leakCheck('Quiet-Purple-91'));
    }

    public function test_the_check_fails_open_when_the_service_errors_or_is_unreachable(): void
    {
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('down', 503)]);
        $this->assertTrue($this->leakCheck('Anything123'));

        Http::fake(['api.pwnedpasswords.com/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout')]);
        $this->assertTrue($this->leakCheck('Anything123'));
    }

    public function test_nothing_is_sent_when_the_check_is_switched_off(): void
    {
        Http::fake();
        config(['daftari.check_leaked_passwords' => false]);

        $this->assertTrue(Validator::make(['p' => 'Summer2020'], ['p' => [new NotKnownLeakedPassword]])->passes());
        Http::assertNothingSent();
    }
}
