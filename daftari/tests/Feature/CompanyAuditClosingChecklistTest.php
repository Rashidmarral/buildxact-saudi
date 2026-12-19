<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VatReturnPeriod;
use App\Services\Audit\CompanyAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * "Generate a pre-closing checklist: confirm all 2026 supplier bills
 * have been entered, confirm all depreciation has been posted, confirm
 * VAT Input has been reconciled with ZATCA filings, confirm Owner's
 * Drawings have been classified as equity deductions (not expenses)."
 *
 * A different shape from every other Company Audit section: those only
 * ever list a problem, so a clean company shows nothing for them. This
 * is meant to be read start to finish either way — every item renders
 * with a pass/fail, and (unlike the other sections) a failing item never
 * downgrades the overall "Audit-ready" banner, since this is a routine
 * to-do list an owner works through, not a detected mistake.
 */
class CompanyAuditClosingChecklistTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(array $overrides = []): Company
    {
        $company = Company::create(array_merge([
            'name' => 'Closing Co.', 'slug' => 'closing-'.uniqid(),
            'vat_number' => '300012345600003', 'cr_number' => 'CRN123456',
            'street_name' => 'King Fahd Road', 'building_number' => '1234',
            'district' => 'Al Olaya', 'city' => 'Riyadh', 'postal_code' => '12345',
        ], $overrides));
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function checklist(Company $company, $from = null, $to = null): Collection
    {
        return app(CompanyAuditService::class)->closingChecklist($company, $from ?? now()->startOfYear(), $to ?? now()->endOfYear());
    }

    private function item(Collection $checklist, string $key): array
    {
        return $checklist->firstWhere('key', $key);
    }

    public function test_a_draft_bill_fails_the_bills_entered_check(): void
    {
        $company = $this->makeCompany();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);
        Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-1',
            'status' => 'draft', 'bill_date' => now()->toDateString(), 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);

        $item = $this->item($this->checklist($company), 'bills_entered');

        $this->assertFalse($item['ok']);
    }

    public function test_a_fully_posted_bill_passes_the_bills_entered_check(): void
    {
        $company = $this->makeCompany();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);
        Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-1',
            'status' => 'posted', 'bill_date' => now()->toDateString(), 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);

        $item = $this->item($this->checklist($company), 'bills_entered');

        $this->assertTrue($item['ok']);
    }

    public function test_an_asset_behind_on_depreciation_fails_the_depreciation_check(): void
    {
        $company = $this->makeCompany();
        FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Delivery Van', 'category' => 'vehicle',
            'acquisition_date' => now()->subMonths(6)->startOfMonth(), 'acquisition_cost' => 12000,
            'salvage_value' => 0, 'useful_life_years' => 5, 'depreciation_method' => 'straight_line',
            'status' => 'active', 'accumulated_depreciation' => 0,
        ]);

        $item = $this->item($this->checklist($company), 'depreciation_posted');

        $this->assertFalse($item['ok']);
    }

    public function test_an_asset_fully_caught_up_on_depreciation_passes(): void
    {
        $company = $this->makeCompany();
        $acquisitionDate = now()->subMonths(6)->startOfMonth();
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Delivery Van', 'category' => 'vehicle',
            'acquisition_date' => $acquisitionDate, 'acquisition_cost' => 12000,
            'salvage_value' => 0, 'useful_life_years' => 5, 'depreciation_method' => 'straight_line',
            'status' => 'active', 'accumulated_depreciation' => 0,
        ]);
        $to = now();
        $monthsElapsed = $acquisitionDate->diffInMonths($to) + 1;
        $asset->update(['accumulated_depreciation' => $asset->monthlyDepreciation() * $monthsElapsed]);

        $item = $this->item($this->checklist($company, now()->startOfYear(), $to), 'depreciation_posted');

        $this->assertTrue($item['ok']);
    }

    public function test_a_disposed_asset_is_never_checked_for_depreciation(): void
    {
        $company = $this->makeCompany();
        FixedAsset::create([
            'company_id' => $company->id, 'name' => 'Old Printer', 'category' => 'equipment',
            'acquisition_date' => now()->subYears(2), 'acquisition_cost' => 1000,
            'salvage_value' => 0, 'useful_life_years' => 3, 'depreciation_method' => 'straight_line',
            'status' => 'disposed', 'disposed_at' => now()->subMonth(), 'accumulated_depreciation' => 100,
        ]);

        $item = $this->item($this->checklist($company), 'depreciation_posted');

        $this->assertTrue($item['ok']);
    }

    public function test_a_company_not_vat_registered_passes_the_vat_check_as_not_applicable(): void
    {
        $company = $this->makeCompany(['vat_number' => null]);

        $item = $this->item($this->checklist($company), 'vat_reconciled');

        $this->assertTrue($item['ok']);
        $this->assertStringContainsString('Not applicable', $item['detail']);
    }

    public function test_a_vat_registered_company_that_never_filed_fails_the_vat_check(): void
    {
        $company = $this->makeCompany();

        $item = $this->item($this->checklist($company), 'vat_reconciled');

        $this->assertFalse($item['ok']);
    }

    public function test_a_vat_registered_company_with_a_matching_filed_return_passes(): void
    {
        $company = $this->makeCompany();
        $from = now()->startOfYear();
        VatReturnPeriod::create([
            'company_id' => $company->id, 'period_start' => $from, 'period_end' => $from->copy()->addMonths(2)->endOfMonth(),
            'output_tax' => 0, 'input_tax_purchases' => 0, 'expense_tax' => 0, 'net_recoverable_input_tax' => 0,
            'credit_brought_forward' => 0, 'amount_payable' => 0, 'credit_carried_forward' => 0,
        ]);

        $item = $this->item($this->checklist($company, $from, now()->endOfYear()), 'vat_reconciled');

        $this->assertTrue($item['ok']);
    }

    public function test_a_custom_drawings_account_coded_as_an_expense_fails_the_drawings_check(): void
    {
        $company = $this->makeCompany();
        Account::create(['company_id' => $company->id, 'code' => '5999', 'name' => "Owner's Drawing (misc)", 'type' => 'expense', 'normal_balance' => 'debit']);

        $item = $this->item($this->checklist($company), 'drawings_classified');

        $this->assertFalse($item['ok']);
        $this->assertStringContainsString("Owner's Drawing (misc)", $item['detail']);
    }

    public function test_the_default_seeded_chart_of_accounts_passes_the_drawings_check(): void
    {
        $company = $this->makeCompany();

        $item = $this->item($this->checklist($company), 'drawings_classified');

        $this->assertTrue($item['ok']);
    }

    public function test_a_failing_checklist_item_never_downgrades_the_overall_audit_ready_banner(): void
    {
        $company = $this->makeCompany();

        // VAT-registered but never filed — fails the VAT checklist item —
        // yet the company has no structural problem of the kind the
        // sections above check for, so the overall status must stay 'ok'.
        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $this->assertFalse($result['closing_checklist']->firstWhere('key', 'vat_reconciled')['ok']);
        $this->assertSame('ok', $result['overall_status']);
    }

    public function test_the_checklist_renders_on_the_audit_page_with_pass_and_fail_items_visible(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $response = $this->actingAs($owner)->get(route('app.audit.index'));

        $response->assertOk();
        $response->assertSee(__('All supplier bills for this period have been entered and posted'));
        $response->assertSee(__("Owner's Drawings is classified as an equity deduction, not an expense"));
        $response->assertSee(__('No VAT return period has been recorded as filed yet.'));
    }
}
