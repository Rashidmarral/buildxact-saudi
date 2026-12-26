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

class BudgetPhasingTest extends TestCase
{
    use RefreshDatabase;

    private function boot2(): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);
        $expense = Account::where('company_id', $c->id)->where('type', 'expense')->orderBy('code')->first();
        $budget = Budget::create(['company_id' => $c->id, 'name' => 'B', 'fiscal_year' => 2027, 'status' => 'active']);
        $line = BudgetLine::create(['budget_id' => $budget->id, 'account_id' => $expense->id, 'amount' => 1200]);

        return [$c, $u, $budget, $line, $expense];
    }

    public function test_unphased_line_keeps_old_behaviour_and_even_months(): void
    {
        [, , , $line] = $this->boot2();
        $this->assertFalse($line->isPhased());
        $this->assertSame(100.0, $line->monthAmount(3));
        $this->assertSame(1200.0, $line->budgetedBetween('2027-01-01', '2027-03-31', 2027)); // unchanged: full annual
    }

    public function test_saving_phasing_sets_months_and_annual_total(): void
    {
        [, , $budget, $line] = $this->boot2();
        $months = array_fill(1, 12, 0);
        $months[1] = 500; $months[2] = 100; $months[12] = 400;

        $this->post(route('app.budgets.phasing.save', $budget), ['months' => [$line->id => $months]])->assertSessionHasNoErrors();

        $line->refresh();
        $this->assertTrue($line->isPhased());
        $this->assertSame(1000.0, (float) $line->amount);
        $this->assertSame(500.0, $line->monthAmount(1));
        // Q1 only covers Jan+Feb+Mar = 600 of the phased budget, not the annual 1000.
        $this->assertSame(600.0, $line->budgetedBetween('2027-01-01', '2027-03-31', 2027));
        // Half of January pro-rated by days (16/31 of 500).
        $this->assertEqualsWithDelta(500 * 16 / 31, $line->budgetedBetween('2027-01-01', '2027-01-16', 2027), 0.01);
    }

    public function test_blank_row_resets_to_even_spread(): void
    {
        [, , $budget, $line] = $this->boot2();
        $line->update(['monthly_amounts' => array_fill(0, 12, 50), 'amount' => 600]);

        $this->post(route('app.budgets.phasing.save', $budget), ['months' => [$line->id => array_fill(1, 12, '')]])->assertSessionHasNoErrors();
        $this->assertFalse($line->fresh()->isPhased());
    }

    public function test_editing_annual_total_scales_the_phasing(): void
    {
        [$c, , $budget, $line, $expense] = $this->boot2();
        $line->update(['monthly_amounts' => array_merge([600], array_fill(0, 11, 0)) , 'amount' => 600]);
        $line->update(['monthly_amounts' => array_merge([300, 300], array_fill(0, 10, 0))]);

        $this->put(route('app.budgets.update', $budget), ['name' => 'B', 'fiscal_year' => 2027, 'lines' => [$expense->id => 1200]])->assertSessionHasNoErrors();

        $new = BudgetLine::where('budget_id', $budget->id)->first();
        $this->assertSame(1200.0, (float) $new->amount);
        $this->assertSame(600.0, $new->monthAmount(1));
        $this->assertSame(600.0, $new->monthAmount(2));
        $this->assertEqualsWithDelta(1200.0, array_sum($new->monthly_amounts), 0.01);
    }

    public function test_monthly_view_shows_actuals_by_month_and_phased_variance_in_summary(): void
    {
        [$c, $u, $budget, $line, $expense] = $this->boot2();
        $line->update(['monthly_amounts' => array_merge([0, 1000], array_fill(0, 10, 0)), 'amount' => 1000]);
        $cash = AccountMapping::resolve($c->id, 'DEFAULT_CASH');
        app(LedgerPostingService::class)->postManual($c, 'Feb spend', \Illuminate\Support\Carbon::parse('2027-02-10'), [
            ['account_id' => $expense->id, 'debit' => 300],
            ['account_id' => $cash->id, 'credit' => 300],
        ]);

        $this->get(route('app.budgets.show', ['budget' => $budget, 'view' => 'monthly']))->assertOk()->assertSee('300');
        // Summary for Feb only: phased budget 1000 vs actual 300.
        $r = $this->get(route('app.budgets.show', ['budget' => $budget, 'from' => '2027-02-01', 'to' => '2027-02-28']))->assertOk();
        $r->assertSee('1,000.00');
        $this->get(route('app.budgets.phasing', $budget))->assertOk()->assertSee('Phase budget by month');
    }
}
