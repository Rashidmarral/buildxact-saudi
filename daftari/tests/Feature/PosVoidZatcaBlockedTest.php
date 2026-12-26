<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Item;
use App\Models\PosRegister;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Pos\PosSaleService;
use App\Services\Pos\PosShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class PosVoidZatcaBlockedTest extends TestCase
{
    use RefreshDatabase;

    private function sale(array $companyOverrides)
    {
        $company = Company::create(['name' => 'Pos Co', 'slug' => 'pc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR'] + $companyOverrides);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $this->actingAs(User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']));
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'sku' => 'W1', 'unit_price' => 100, 'purchase_price' => 60, 'vat_rate' => 15, 'track_inventory' => false, 'is_active' => true]);
        $shift = app(PosShiftService::class)->open(PosRegister::create(['company_id' => $company->id, 'name' => 'Till']), 0);

        return app(PosSaleService::class)->checkout($shift, [['item_id' => $item->id, 'quantity' => 1]], [['method' => 'cash', 'amount' => 115]], null, app(LedgerPostingService::class));
    }

    public function test_a_phase_2_sale_cannot_be_voided_it_must_be_returned(): void
    {
        $sale = $this->sale([
            'zatca_integration_mode' => Company::ZATCA_MODE_PHASE2, 'zatca_onboarding_status' => 'onboarded',
            'zatca_production_csid' => 'csid', 'zatca_sync_b2c' => true,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reported to ZATCA');
        app(PosSaleService::class)->void($sale, 'mistake', app(LedgerPostingService::class));
    }

    public function test_a_sale_without_zatca_phase_2_can_still_be_voided(): void
    {
        $sale = $this->sale([]);

        app(PosSaleService::class)->void($sale, 'mistake', app(LedgerPostingService::class));

        $this->assertSame('void', $sale->fresh()->status);
    }
}
