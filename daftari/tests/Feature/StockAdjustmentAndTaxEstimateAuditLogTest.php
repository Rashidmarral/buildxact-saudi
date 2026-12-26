<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\IncomeTaxCalculation;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\StockAdjustment;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\ZakatCalculation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * StockAdjustmentController had zero audit logging anywhere, despite
 * store()/revoke() posting/reversing a real GL entry and mutating
 * inventory. ZakatController::destroy() and IncomeTaxController::destroy()
 * deleted a saved estimate with no audit trail, unlike their own store()
 * (zakat.calculate / income_tax.calculate), which already logs.
 */
class StockAdjustmentAndTaxEstimateAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndOwner(): array
    {
        $company = Company::create(['name' => 'Audit Log Co.', 'slug' => 'audit-log-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_recording_and_revoking_a_stock_adjustment_each_write_an_audit_log_entry(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'track_inventory' => true, 'is_active' => true, 'unit_price' => 10]);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Main Warehouse']);

        $this->actingAs($owner)->post(route('app.stock-adjustments.store'), [
            'item_id' => $item->id, 'warehouse_id' => $warehouse->id,
            'type' => 'increase', 'quantity' => 10, 'reason' => 'Stock count correction',
        ])->assertSessionDoesntHaveErrors();

        $adjustment = StockAdjustment::latest('id')->first();
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'stock_adjustment.create')->exists());

        $this->actingAs($owner)->post(route('app.stock-adjustments.revoke', $adjustment))->assertSessionDoesntHaveErrors();

        $this->assertSame('revoked', $adjustment->fresh()->status);
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'stock_adjustment.revoke')->exists());

        $stock = ItemStock::where('item_id', $item->id)->where('warehouse_id', $warehouse->id)->first();
        $this->assertSame(0.0, (float) $stock->quantity);
    }

    public function test_deleting_a_zakat_estimate_writes_an_audit_log_entry(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $zakat = ZakatCalculation::create([
            'company_id' => $company->id, 'created_by' => $owner->id, 'period_end_date' => '2026-12-31',
            'rate_type' => 'standard', 'equity_amount' => 100000, 'zakat_base' => 100000, 'zakat_due' => 2500,
        ]);

        $this->actingAs($owner)->delete(route('app.zakat.destroy', $zakat))->assertSessionDoesntHaveErrors();

        $this->assertSame(0, ZakatCalculation::count());
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'zakat.delete')->where('description', 'like', '%2026-12-31%')->exists());
    }

    public function test_deleting_an_income_tax_estimate_writes_an_audit_log_entry(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $incomeTax = IncomeTaxCalculation::create([
            'company_id' => $company->id, 'created_by' => $owner->id, 'period_end_date' => '2026-12-31',
            'taxable_profit' => 50000, 'tax_due' => 10000,
        ]);

        $this->actingAs($owner)->delete(route('app.income-tax.destroy', $incomeTax))->assertSessionDoesntHaveErrors();

        $this->assertSame(0, IncomeTaxCalculation::count());
        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'income_tax.delete')->where('description', 'like', '%2026-12-31%')->exists());
    }
}
