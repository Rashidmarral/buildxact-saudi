<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Reports\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Balance Sheet Fix: Ensure the Balance Sheet query correctly
 * calculates Net Book Value (Fixed Assets minus Accumulated
 * Depreciation) and shows both lines clearly" — Account::
 * accountBalanceAsOf() returns a balance that's always positive when an
 * account carries a balance on its own normal_balance side, which is
 * correct for an ordinary account but wrong for a contra account:
 * Accumulated Depreciation is type 'asset' with normal_balance 'credit'
 * specifically so a real depreciation credit reads as a positive
 * balance in ITS OWN terms, but summing that directly into "total
 * assets" (as the Balance Sheet used to) added it instead of
 * subtracting it — overstating total assets by the full depreciation
 * balance. Same bug, same fix, for Owner's Drawings (type 'equity',
 * normal_balance 'debit') understating how much it reduces total
 * equity.
 */
class BalanceSheetContraAccountNettingTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndOwner(): array
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_total_assets_nets_accumulated_depreciation_instead_of_adding_it(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $fixedAssets = Account::where('company_id', $company->id)->where('code', '1500')->firstOrFail();
        $accumDep = Account::where('company_id', $company->id)->where('code', '1550')->firstOrFail();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        $depExpense = Account::where('company_id', $company->id)->where('code', '5150')->firstOrFail();
        $ledger = app(LedgerPostingService::class);

        $ledger->postManual($company, 'Buy asset', now(), [
            ['account_id' => $fixedAssets->id, 'debit' => 90000],
            ['account_id' => $equity->id, 'credit' => 90000],
        ]);
        $ledger->postManual($company, 'Depreciation', now(), [
            ['account_id' => $depExpense->id, 'debit' => 15000],
            ['account_id' => $accumDep->id, 'credit' => 15000],
        ]);

        $bs = app(FinancialReportService::class)->balanceSheet($company, now());

        $this->assertEqualsWithDelta(75000.0, $bs['totalAssets'], 0.01, 'Net Book Value: 90,000 Fixed Assets minus 15,000 Accumulated Depreciation.');
        $this->assertTrue($bs['balanced']);

        $fixedAssetsRow = $bs['assets']->first(fn ($r) => $r['account']->code === '1500');
        $accumDepRow = $bs['assets']->first(fn ($r) => $r['account']->code === '1550');
        // 'balance' stays each account's own raw, normal-balance-signed
        // figure (so Account::drCrSuffix() and every other existing
        // Dr/Cr display keyed off it is unaffected) — only 'contribution'
        // is sign-flipped for summing.
        $this->assertEqualsWithDelta(90000.0, $fixedAssetsRow['balance'], 0.01);
        $this->assertEqualsWithDelta(90000.0, $fixedAssetsRow['contribution'], 0.01);
        $this->assertEqualsWithDelta(15000.0, $accumDepRow['balance'], 0.01);
        $this->assertEqualsWithDelta(-15000.0, $accumDepRow['contribution'], 0.01);
    }

    public function test_total_equity_nets_owners_drawings_instead_of_adding_it(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        $drawings = Account::where('company_id', $company->id)->where('code', '3100')->firstOrFail();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();
        $ledger = app(LedgerPostingService::class);

        $ledger->postManual($company, 'Capital contribution', now(), [
            ['account_id' => $bank->id, 'debit' => 50000],
            ['account_id' => $equity->id, 'credit' => 50000],
        ]);
        $ledger->postManual($company, 'Owner drawing', now(), [
            ['account_id' => $drawings->id, 'debit' => 8000],
            ['account_id' => $bank->id, 'credit' => 8000],
        ]);

        $bs = app(FinancialReportService::class)->balanceSheet($company, now());

        $this->assertEqualsWithDelta(42000.0, $bs['totalAssets'], 0.01, 'Bank: 50,000 in minus 8,000 drawn out.');
        $this->assertEqualsWithDelta(42000.0, $bs['totalEquity'], 0.01, 'Equity: 50,000 contributed minus 8,000 drawn out.');
        $this->assertTrue($bs['balanced']);
    }

    public function test_the_grouped_two_sided_view_also_nets_the_fixed_assets_category_subtotal(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $fixedAssets = Account::where('company_id', $company->id)->where('code', '1500')->firstOrFail();
        $accumDep = Account::where('company_id', $company->id)->where('code', '1550')->firstOrFail();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        $depExpense = Account::where('company_id', $company->id)->where('code', '5150')->firstOrFail();
        $ledger = app(LedgerPostingService::class);

        $ledger->postManual($company, 'Buy asset', now(), [
            ['account_id' => $fixedAssets->id, 'debit' => 90000],
            ['account_id' => $equity->id, 'credit' => 90000],
        ]);
        $ledger->postManual($company, 'Depreciation', now(), [
            ['account_id' => $depExpense->id, 'debit' => 15000],
            ['account_id' => $accumDep->id, 'credit' => 15000],
        ]);

        $page = $this->actingAs($owner)->get(route('app.reports.balance-sheet-detailed'));

        $page->assertOk()
            ->assertSee('Fixed Assets')
            ->assertSee('Accumulated Depreciation')
            ->assertSee(number_format(75000, 2));
    }
}
