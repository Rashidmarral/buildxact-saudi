<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetCostCenterTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $company = Company::create(['name' => 'CC Co', 'slug' => 'cc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);
        $expense = Account::create(['company_id' => $company->id, 'code' => '5998', 'name' => 'Marketing', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        $riyadh = CostCenter::create(['company_id' => $company->id, 'code' => 'RUH', 'name' => 'Riyadh', 'type' => 'department', 'is_active' => true]);
        $jeddah = CostCenter::create(['company_id' => $company->id, 'code' => 'JED', 'name' => 'Jeddah', 'type' => 'department', 'is_active' => true]);

        return [$company, $owner, $expense, $cash, $riyadh, $jeddah];
    }

    private function spend(Company $company, Account $expense, Account $cash, float $amount, ?int $costCenterId): void
    {
        app(LedgerPostingService::class)->postManual($company, 'spend', now(), [
            ['account_id' => $expense->id, 'debit' => $amount, 'cost_center_id' => $costCenterId],
            ['account_id' => $cash->id, 'credit' => $amount],
        ]);
    }

    public function test_a_cost_center_budget_is_compared_only_with_that_cost_centers_spending(): void
    {
        [$company, $owner, $expense, $cash, $riyadh, $jeddah] = $this->world();
        $this->spend($company, $expense, $cash, 300, $riyadh->id);
        $this->spend($company, $expense, $cash, 700, $jeddah->id);
        $this->spend($company, $expense, $cash, 50, null);

        $this->post(route('app.budgets.store'), ['name' => 'Riyadh FY', 'fiscal_year' => now()->year, 'cost_center_id' => $riyadh->id, 'lines' => [$expense->id => 1000]])->assertRedirect();
        $this->post(route('app.budgets.store'), ['name' => 'Company FY', 'fiscal_year' => now()->year, 'lines' => [$expense->id => 5000]])->assertRedirect();

        $ruh = Budget::where('name', 'Riyadh FY')->firstOrFail();
        $all = Budget::where('name', 'Company FY')->firstOrFail();
        $this->assertSame($riyadh->id, $ruh->cost_center_id);
        $this->assertNull($all->cost_center_id);

        $ruhRows = $this->get(route('app.budgets.show', $ruh))->assertOk()->assertSee('RUH')->viewData('rows');
        $this->assertEquals(300.0, $ruhRows->first()['actual']);

        $allRows = $this->get(route('app.budgets.show', $all))->assertOk()->viewData('rows');
        $this->assertEquals(1050.0, $allRows->first()['actual']);   // company-wide still counts everything

        $this->get(route('app.budgets.show', ['budget' => $ruh, 'view' => 'monthly']))->assertOk();
        $this->get(route('app.budgets.index'))->assertOk()->assertSee('RUH');
    }

    public function test_one_budget_per_year_per_scope(): void
    {
        [$company, $owner, $expense, $cash, $riyadh, $jeddah] = $this->world();
        $y = now()->year;
        $body = fn (array $extra = []) => array_merge(['name' => 'B', 'fiscal_year' => $y, 'lines' => [$expense->id => 100]], $extra);

        $this->post(route('app.budgets.store'), $body())->assertSessionHasNoErrors();
        $this->post(route('app.budgets.store'), $body())->assertSessionHasErrors('fiscal_year');                       // second company-wide
        $this->post(route('app.budgets.store'), $body(['cost_center_id' => $riyadh->id]))->assertSessionHasNoErrors(); // a cost center may share the year
        $this->post(route('app.budgets.store'), $body(['cost_center_id' => $riyadh->id]))->assertSessionHasErrors('fiscal_year');
        $this->post(route('app.budgets.store'), $body(['cost_center_id' => $jeddah->id]))->assertSessionHasNoErrors();
        $this->assertSame(3, Budget::count());
    }

    public function test_another_companys_cost_center_is_rejected(): void
    {
        [$company, $owner, $expense] = $this->world();
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = CostCenter::create(['company_id' => $other->id, 'code' => 'X', 'name' => 'Foreign', 'type' => 'department', 'is_active' => true]);

        $this->post(route('app.budgets.store'), ['name' => 'B', 'fiscal_year' => now()->year, 'cost_center_id' => $foreign->id, 'lines' => [$expense->id => 100]])
            ->assertSessionHasErrors('cost_center_id');
        $this->assertSame(0, Budget::count());
    }

    public function test_budget_alerts_use_the_cost_centers_spending(): void
    {
        [$company, $owner, $expense, $cash, $riyadh, $jeddah] = $this->world();
        $budget = Budget::create(['company_id' => $company->id, 'cost_center_id' => $riyadh->id, 'name' => 'RUH', 'fiscal_year' => now()->year, 'status' => 'active']);
        $line = BudgetLine::create(['budget_id' => $budget->id, 'account_id' => $expense->id, 'amount' => 1000]);

        $this->spend($company, $expense, $cash, 950, $jeddah->id);   // other cost center: must not count
        $this->artisan('budgets:send-alerts');
        $this->assertSame(0, $owner->notifications()->count());

        $this->spend($company, $expense, $cash, 850, $riyadh->id);
        $this->artisan('budgets:send-alerts');
        $this->assertSame(1, $owner->notifications()->count());
        $this->assertSame(80, $line->fresh()->alert_level);
    }

    public function test_budget_pdf_and_csv_exports_still_work_for_a_cost_center_budget(): void
    {
        [$company, $owner, $expense, $cash, $riyadh] = $this->world();
        $budget = Budget::create(['company_id' => $company->id, 'cost_center_id' => $riyadh->id, 'name' => 'RUH', 'fiscal_year' => now()->year, 'status' => 'active']);
        BudgetLine::create(['budget_id' => $budget->id, 'account_id' => $expense->id, 'amount' => 100]);

        $this->get(route('app.budgets.show', ['budget' => $budget, 'export' => 'csv']))->assertOk();
        $this->get(route('app.budgets.show', ['budget' => $budget, 'export' => 'pdf']))->assertOk();
    }
}
