<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardPeriodTest extends TestCase
{
    use RefreshDatabase;

    private function boot(): Company
    {
        $this->travelTo(now()->setDate(2026, 5, 15));
        $company = Company::create(['name' => 'Period Co.', 'slug' => 'per-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $this->actingAs(User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']));
        foreach ([['2026-05-10', 111], ['2026-04-10', 222], ['2026-02-10', 333]] as [$date, $amount]) {
            Expense::create(['company_id' => $company->id, 'gross_amount' => $amount, 'amount' => $amount, 'vat_amount' => 0, 'tax_category' => 'zero_rated', 'expense_date' => $date, 'status' => 'approved']);
        }

        return $company;
    }

    public function test_it_shows_this_month_by_default_with_the_old_labels(): void
    {
        $this->boot();

        $this->get(route('app.dashboard'))->assertOk()
            ->assertSee('Expenses this month')->assertSee('111.00')->assertDontSee('222.00')
            ->assertSee('dashboard-period', false);
    }

    public function test_it_switches_to_last_month_and_the_quarter_and_the_year(): void
    {
        $this->boot();

        $this->get(route('app.dashboard', ['period' => 'last_month']))
            ->assertSee('Expenses · Last month')->assertSee('222.00')->assertDontSee('111.00');

        $this->get(route('app.dashboard', ['period' => 'this_quarter']))
            ->assertSee('Expenses · This quarter')->assertSee('333.00');

        $this->get(route('app.dashboard', ['period' => 'this_year']))
            ->assertSee('Expenses · This year')->assertSee('666.00');
    }

    public function test_an_unknown_period_falls_back_to_this_month(): void
    {
        $this->boot();

        $this->get(route('app.dashboard', ['period' => 'whatever']))->assertOk()->assertSee('Expenses this month');
    }
}
