<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LastSignInTest extends TestCase
{
    use RefreshDatabase;

    public function test_signing_in_stamps_the_time_and_the_team_page_shows_it(): void
    {
        $company = Company::create(['name' => 'Team Co.', 'slug' => 'team-'.uniqid(), 'status' => 'active']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active', 'password' => bcrypt('Secret#12345')]);
        $this->assertNull($owner->fresh()->last_login_at);

        $this->post(route('login'), ['email' => $owner->email, 'password' => 'Secret#12345'])->assertRedirect();

        $stamped = $owner->fresh()->last_login_at;
        $this->assertNotNull($stamped);
        $this->assertTrue($stamped->diffInSeconds(now()) < 30);

        $this->actingAs($owner)->get(route('app.team.index'))->assertOk()->assertSee('Last sign-in')->assertSee('seconds ago');
    }

    public function test_a_failed_login_does_not_stamp(): void
    {
        $company = Company::create(['name' => 'Team Co.', 'slug' => 'team-'.uniqid(), 'status' => 'active']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active', 'password' => bcrypt('Secret#12345')]);

        $this->post(route('login'), ['email' => $owner->email, 'password' => 'wrong'])->assertSessionHasErrors();

        $this->assertNull($owner->fresh()->last_login_at);
    }

    public function test_the_team_page_says_when_no_sign_in_is_recorded(): void
    {
        $company = Company::create(['name' => 'Team Co.', 'slug' => 'team-'.uniqid(), 'status' => 'active']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'invited', 'name' => 'Pending Person']);

        $this->actingAs($owner)->get(route('app.team.index'))->assertOk()->assertSee('Not recorded yet')->assertSee('Not accepted yet');
    }
}
