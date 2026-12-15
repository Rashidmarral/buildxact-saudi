<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\User;
use App\Services\Accounting\AssetDepreciationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FixedAssetRegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_register_as_of_a_past_date_backs_out_later_depreciation_and_projects_the_schedule(): void
    {
        $company = Company::create(['name' => 'R Co', 'slug' => 'r-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        // 12,000 over 1 year = 1,000/month, bought Jan 2027.
        $asset = FixedAsset::create(['company_id' => $company->id, 'name' => 'Press', 'acquisition_date' => '2027-01-01', 'acquisition_cost' => 12000,
            'salvage_value' => 0, 'useful_life_years' => 1, 'status' => 'active']);
        $late = FixedAsset::create(['company_id' => $company->id, 'name' => 'Later buy', 'acquisition_date' => '2027-06-01', 'acquisition_cost' => 500,
            'salvage_value' => 0, 'useful_life_years' => 5, 'status' => 'active']);

        Carbon::setTestNow('2027-03-20');
        app(AssetDepreciationService::class)->postCatchUpForCompany($company);   // Jan, Feb, Mar = 3,000
        $this->assertEquals(3000.00, (float) $asset->fresh()->accumulated_depreciation);

        // At month end: 3,000 accumulated; the June purchase is not on the register yet.
        $res = $this->get(route('app.reports.fixed-asset-register', ['as_of' => '2027-03-31']))->assertOk()->assertSee('Press')->assertDontSee('Later buy');
        $this->assertSame(3000.0, $res->viewData('totals')['accumulated']);
        $this->assertSame(9000.0, $res->viewData('totals')['nbv']);

        // Mid-March: March's charge (dated 31 Mar) had not happened yet.
        $this->assertSame(2000.0, $this->get(route('app.reports.fixed-asset-register', ['as_of' => '2027-03-20']))->viewData('totals')['accumulated']);

        // As of 31 Jan only January's 1,000 had been depreciated.
        $res = $this->get(route('app.reports.fixed-asset-register', ['as_of' => '2027-01-31']));
        $this->assertSame(1000.0, $res->viewData('totals')['accumulated']);
        $this->assertSame(11000.0, $res->viewData('totals')['nbv']);

        // Before it was bought: nothing.
        $this->assertSame(0.0, $this->get(route('app.reports.fixed-asset-register', ['as_of' => '2026-12-31']))->viewData('totals')['cost']);

        // Schedule (starts next month = April): Press 1,000/month until December;
        // the 500 asset (5 years = 8.33/month) only starts in June.
        $schedule = $this->get(route('app.reports.fixed-asset-register', ['as_of' => '2027-03-31', 'months' => 12]))->viewData('schedule');
        $byMonth = collect($schedule)->pluck('amount', 'month');
        $this->assertSame(1000.0, $byMonth['2027-04']);
        $this->assertSame(1000.0, $byMonth['2027-05']);
        $this->assertSame(1008.33, $byMonth['2027-06']);
        $this->assertSame(1008.33, $byMonth['2027-12']);
        $this->assertSame(8.33, $byMonth['2028-01']);

        $csv = $this->get(route('app.reports.fixed-asset-register', ['as_of' => '2027-03-20', 'export' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
    }

}
