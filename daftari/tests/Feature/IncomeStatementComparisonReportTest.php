<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncomeStatementComparisonReportTest extends TestCase
{
    use RefreshDatabase;

    private function company(): array
    {
        $company = Company::create(['name' => 'Cmp Co.', 'slug' => 'cmp-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function bill(Company $company, string $no, \Carbon\Carbon $date, float $amount): void
    {
        $supplier = Supplier::firstOrCreate(['company_id' => $company->id, 'name' => 'Vendor']);
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => $no, 'bill_date' => $date,
            'status' => 'posted', 'currency' => 'SAR', 'subtotal' => $amount, 'vat_total' => 0, 'total' => $amount,
        ]);
        app(LedgerPostingService::class)->postBillPosted($bill->fresh());
    }

    public function test_it_lines_up_both_periods_and_the_change(): void
    {
        [$company, $owner] = $this->company();
        $this->bill($company, 'B-NOW', now()->startOfYear()->addMonths(1), 300);
        $this->bill($company, 'B-PRIOR', now()->startOfYear()->addMonths(1)->subYear(), 200);

        $response = $this->actingAs($owner)->get(route('app.reports.income-statement-comparison', ['period' => 'this_year', 'compare' => 'prior_year']))->assertOk();
        $totals = $response->viewData('totals');
        $sections = $response->viewData('sections');

        $this->assertTrue($response->viewData('hasPrior'));
        $this->assertEqualsWithDelta(300.0, (float) collect($sections['directExpenses']['categories'])->merge($sections['indirectExpenses']['categories'])->sum('cur'), 0.001);
        $this->assertEqualsWithDelta(200.0, (float) collect($sections['directExpenses']['categories'])->merge($sections['indirectExpenses']['categories'])->sum('prior'), 0.001);
        $this->assertEqualsWithDelta(-300.0, $totals['netProfit']['cur'], 0.001);
        $this->assertEqualsWithDelta(-200.0, $totals['netProfit']['prior'], 0.001);
        $response->assertSee('Income statement comparison');
    }

    public function test_the_current_column_matches_the_plain_income_statement(): void
    {
        [$company, $owner] = $this->company();
        $this->bill($company, 'B-1', now()->startOfYear()->addMonth(), 450);

        $plain = $this->actingAs($owner)->get(route('app.reports.income-statement', ['period' => 'this_year']))->viewData('netProfit');
        $totals = $this->actingAs($owner)->get(route('app.reports.income-statement-comparison', ['period' => 'this_year', 'compare' => 'prior_year']))->viewData('totals');

        $this->assertEqualsWithDelta((float) $plain, $totals['netProfit']['cur'], 0.001);
    }

    public function test_with_no_comparison_only_the_current_column_shows(): void
    {
        [$company, $owner] = $this->company();
        $this->bill($company, 'B-1', now()->startOfYear()->addMonth(), 100);

        $response = $this->actingAs($owner)->get(route('app.reports.income-statement-comparison', ['period' => 'this_year', 'compare' => 'none']))->assertOk();
        $this->assertFalse($response->viewData('hasPrior'));
        $response->assertDontSee('Change %');
    }

    public function test_the_csv_export_downloads_and_carries_both_columns(): void
    {
        [$company, $owner] = $this->company();
        $this->bill($company, 'B-NOW', now()->startOfYear()->addMonth(), 300);
        $this->bill($company, 'B-PRIOR', now()->startOfYear()->addMonth()->subYear(), 150);

        $response = $this->actingAs($owner)->get(route('app.reports.income-statement-comparison', ['period' => 'this_year', 'compare' => 'prior_year', 'export' => 'csv']))->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('Change %', $csv);
        $this->assertStringContainsString('300.00', $csv);
        $this->assertStringContainsString('150.00', $csv);
    }

    public function test_another_companys_figures_never_appear(): void
    {
        [$a] = $this->company();
        [, $ownerB] = $this->company();
        $this->bill($a, 'B-A', now()->startOfYear()->addMonth(), 999);

        $totals = $this->actingAs($ownerB)->get(route('app.reports.income-statement-comparison', ['period' => 'this_year']))->viewData('totals');
        $this->assertEqualsWithDelta(0.0, $totals['netProfit']['cur'], 0.001);
    }
}
