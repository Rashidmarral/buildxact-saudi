<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Item;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\Zatca\ZatcaReadinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZatcaReadinessTest extends TestCase
{
    use RefreshDatabase;

    private function statusOf(array $checks, string $key): string
    {
        return collect($checks)->firstWhere('key', $key)['status'];
    }

    public function test_it_flags_missing_seller_data_bad_units_and_unreasoned_tax_rates(): void
    {
        $company = Company::create(['name' => 'Go Live Co', 'slug' => 'gl-'.uniqid(), 'currency' => 'SAR', 'vat_number' => '12345', 'zatca_integration_mode' => Company::ZATCA_MODE_PHASE2, 'timezone' => 'UTC']);
        TaxRate::create(['company_id' => $company->id, 'name' => 'Zero no reason', 'rate' => 0, 'type' => TaxRate::TYPE_ZERO_RATED, 'is_active' => true]);
        Item::create(['company_id' => $company->id, 'name' => 'X', 'unit_price' => 1, 'unit_code' => 'ROLLS??']);

        $checks = app(ZatcaReadinessService::class)->check($company);

        $this->assertSame('fail', $this->statusOf($checks, 'vat_number'));
        $this->assertSame('fail', $this->statusOf($checks, 'address'));
        $this->assertSame('fail', $this->statusOf($checks, 'onboarded'));
        $this->assertSame('fail', $this->statusOf($checks, 'tax_rates'));
        $this->assertSame('warn', $this->statusOf($checks, 'units'));
        $this->assertSame('warn', $this->statusOf($checks, 'timezone'));
        $this->assertSame('warn', $this->statusOf($checks, 'environment'));
    }

    public function test_a_complete_company_passes_the_data_checks(): void
    {
        $company = Company::create([
            'name' => 'Ready Co', 'slug' => 'rd-'.uniqid(), 'currency' => 'SAR', 'vat_number' => '300012345600003', 'cr_number' => '1010123456',
            'street_name' => 'King Road', 'building_number' => '1234', 'district' => 'Olaya', 'city' => 'Riyadh', 'postal_code' => '12345',
            'timezone' => 'Asia/Riyadh', 'zatca_integration_mode' => Company::ZATCA_MODE_PHASE2, 'zatca_environment' => 'production', 'zatca_sync_frequency' => 'instant',
        ]);

        $checks = app(ZatcaReadinessService::class)->check($company);

        foreach (['vat_number', 'cr_number', 'address', 'currency', 'timezone', 'units', 'tax_rates', 'sync', 'failed', 'pending'] as $key) {
            $this->assertSame('ok', $this->statusOf($checks, $key), $key);
        }
    }

    public function test_the_command_runs_and_fails_when_a_check_fails(): void
    {
        $company = Company::create(['name' => 'Bad Co', 'slug' => 'bd-'.uniqid(), 'currency' => 'SAR', 'zatca_integration_mode' => Company::ZATCA_MODE_PHASE2]);

        $this->artisan('zatca:readiness', ['company' => $company->id])->assertFailed();
    }
}
