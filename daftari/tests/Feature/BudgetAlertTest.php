<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_alerts_fire_once_at_80_and_once_at_100_and_ignore_revenue_lines(): void
    {
        $company = Company::create(['name' => 'BA Co.', 'slug' => 'ba-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $expense = Account::create(['company_id' => $company->id, 'code' => '5998', 'name' => 'Marketing', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);
        $revenue = Account::create(['company_id' => $company->id, 'code' => '4998', 'name' => 'Sales', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true]);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        $budget = Budget::create(['company_id' => $company->id, 'name' => 'FY', 'fiscal_year' => now()->year, 'status' => 'active']);
        $line = BudgetLine::create(['budget_id' => $budget->id, 'account_id' => $expense->id, 'amount' => 1000]);
        BudgetLine::create(['budget_id' => $budget->id, 'account_id' => $revenue->id, 'amount' => 10]);

        $spend = function (float $amount) use ($company, $expense, $cash) {
            app(LedgerPostingService::class)->postManual($company, 'spend', now(), [['account_id' => $expense->id, 'debit' => $amount], ['account_id' => $cash->id, 'credit' => $amount]]);
        };

        $this->artisan('budgets:send-alerts');
        $this->assertSame(0, $owner->notifications()->count());

        $spend(850);
        $this->artisan('budgets:send-alerts');
        $this->artisan('budgets:send-alerts'); // no repeat
        $this->assertSame(1, $owner->notifications()->count());
        $this->assertSame(80, $line->fresh()->alert_level);
        $this->assertStringContainsString('Budget at 80%', $owner->notifications()->first()->data['title']);

        $spend(200);
        $this->artisan('budgets:send-alerts');
        $this->artisan('budgets:send-alerts');
        $this->assertSame(2, $owner->notifications()->count());
        $this->assertSame(100, $line->fresh()->alert_level);
    }
}
