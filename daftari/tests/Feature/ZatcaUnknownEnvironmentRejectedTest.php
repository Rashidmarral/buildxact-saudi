<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\Zatca\ZatcaApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ZatcaApiClient::baseUrl() silently defaulted to the developer sandbox
 * URL for any environment string it didn't recognize, and
 * Company::switchZatcaEnvironment() had no validation of its own either —
 * both only ever got a safe value because their one current caller
 * (ZatcaController::updateSettings()) validates against
 * 'in:developer,simulation,production' first. That made the safety entirely
 * incidental: a future caller that bypassed that validation (a new API
 * endpoint, a bulk import, a direct admin edit) could silently route a
 * real production submission to the sandbox gateway, or land a company on
 * a bogus environment value, with no error raised anywhere. Both methods
 * now throw on an unrecognized value instead.
 */
class ZatcaUnknownEnvironmentRejectedTest extends TestCase
{
    use RefreshDatabase;

    public function test_base_url_throws_for_an_unrecognized_environment_instead_of_defaulting_to_developer(): void
    {
        $client = new ZatcaApiClient;

        $this->expectException(\InvalidArgumentException::class);

        $client->baseUrl('staging');
    }

    public function test_base_url_still_resolves_every_real_environment(): void
    {
        $client = new ZatcaApiClient;

        $this->assertSame(ZatcaApiClient::BASE_URLS['developer'], $client->baseUrl('developer'));
        $this->assertSame(ZatcaApiClient::BASE_URLS['simulation'], $client->baseUrl('simulation'));
        $this->assertSame(ZatcaApiClient::BASE_URLS['production'], $client->baseUrl('production'));
    }

    public function test_switch_zatca_environment_throws_for_an_unrecognized_value(): void
    {
        $company = Company::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid()]);

        $this->expectException(\InvalidArgumentException::class);

        $company->switchZatcaEnvironment('staging');
    }

    public function test_switch_zatca_environment_still_accepts_every_real_environment(): void
    {
        // refresh() pulls back companies.zatca_icv_counter's DB-level
        // default of 0 — Company::create()'s in-memory instance otherwise
        // has it as null, and switchZatcaEnvironment()'s stash write
        // hits zatca_environment_credentials.icv_counter's NOT NULL
        // constraint on the second switch in this test. Any real company
        // reaches this method only after being fetched from the database
        // at least once, so this is purely a test-fixture nuance, not a
        // behavior this guard changes.
        $company = Company::create(['name' => 'Acme', 'slug' => 'acme-'.uniqid()])->refresh();

        $company->switchZatcaEnvironment('simulation');
        $this->assertSame('simulation', $company->zatca_environment);

        $company->switchZatcaEnvironment('production');
        $this->assertSame('production', $company->zatca_environment);

        $company->switchZatcaEnvironment('developer');
        $this->assertSame('developer', $company->zatca_environment);
    }
}
