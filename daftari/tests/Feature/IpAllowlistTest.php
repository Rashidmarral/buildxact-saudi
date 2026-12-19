<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Support\IpAllowlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IpAllowlistTest extends TestCase
{
    use RefreshDatabase;

    public function test_matching_rules(): void
    {
        $list = "# office\n203.0.113.7\n10.1.0.0/16   # vpn\n2001:db8::/32\n";
        $this->assertTrue(IpAllowlist::allows($list, '203.0.113.7'));
        $this->assertTrue(IpAllowlist::allows($list, '10.1.200.9'));
        $this->assertTrue(IpAllowlist::allows($list, '2001:db8::1'));
        $this->assertFalse(IpAllowlist::allows($list, '203.0.113.8'));
        $this->assertFalse(IpAllowlist::allows($list, '10.2.0.1'));
        $this->assertTrue(IpAllowlist::allows('', '8.8.8.8'));
        $this->assertTrue(IpAllowlist::allows(null, '8.8.8.8'));
        $this->assertSame(['nonsense', '10.0.0.0/99', '1.2.3.4/'], IpAllowlist::invalid("nonsense\n10.0.0.0/99\n1.2.3.4/\n10.0.0.1"));
    }

    private function owner(?string $list): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'ip_allowlist' => $list]);

        return [$c, User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active'])];
    }

    public function test_request_from_an_unlisted_address_ends_the_session(): void
    {
        [$c, $owner] = $this->owner('203.0.113.7');
        $this->actingAs($owner)->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get(route('app.dashboard'))
            ->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.blocked_ip']);
    }

    public function test_listed_address_and_empty_list_pass(): void
    {
        [$c, $owner] = $this->owner('203.0.113.0/24');
        $this->actingAs($owner)->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->get(route('app.items.index'))->assertOk();

        [$c2, $owner2] = $this->owner(null);
        $this->actingAs($owner2)->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->get(route('app.items.index'))->assertOk();
    }

    public function test_owner_cannot_save_a_list_that_locks_themselves_out_or_is_malformed(): void
    {
        [$c, $owner] = $this->owner(null);
        $post = fn (string $list) => $this->actingAs($owner)->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->put(route('app.settings.update'), ['name' => 'Co', 'invoice_prefix' => 'INV', 'primary_customer_type' => 'mixed', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up', 'ip_allowlist' => $list]);

        $post('198.51.100.1')->assertSessionHasErrors('ip_allowlist');
        $post('banana')->assertSessionHasErrors('ip_allowlist');
        $this->assertNull($c->fresh()->ip_allowlist);

        $post("203.0.113.0/24\n# office")->assertSessionHasNoErrors();
        $this->assertSame('203.0.113.0/24', $c->fresh()->ip_allowlist);
    }
}
