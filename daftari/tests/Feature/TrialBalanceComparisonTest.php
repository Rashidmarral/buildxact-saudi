<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TrialBalanceComparisonTest extends TestCase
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
        $cash = AccountMapping::resolve($c->id, 'DEFAULT_CASH');
        $ledger = app(LedgerPostingService::class);
        $ledger->postManual($c, 'Last year', Carbon::parse('2026-03-10'), [['account_id' => $expense->id, 'debit' => 200], ['account_id' => $cash->id, 'credit' => 200]]);
        $ledger->postManual($c, 'This year', Carbon::parse('2027-03-10'), [['account_id' => $expense->id, 'debit' => 500], ['account_id' => $cash->id, 'credit' => 500]]);

        return [$c, $expense];
    }

    public function test_no_comparison_by_default(): void
    {
        $this->boot2();
        $this->get(route('app.reports.trial-balance', ['period' => 'custom', 'from' => '2027-03-01', 'to' => '2027-03-31']))
            ->assertOk()->assertDontSee('Comparison with');
    }

    public function test_same_period_last_year_shows_both_closings_and_change(): void
    {
        [$c, $expense] = $this->boot2();
        foreach (['trial-balance', 'trial-balance-detailed'] as $route) {
            $r = $this->get(route('app.reports.'.$route, ['period' => 'custom', 'from' => '2027-03-01', 'to' => '2027-03-31', 'compare' => 'previous_year']))->assertOk();
            $r->assertSee('Comparison with')->assertSee('2026-03-01')->assertSee($expense->name);
        }
        // Closing balances are cumulative: 200 last March, 700 this March → change 500.
        $html = $this->get(route('app.reports.trial-balance', ['period' => 'custom', 'from' => '2027-03-01', 'to' => '2027-03-31', 'compare' => 'previous_year']))->getContent();
        $this->assertStringContainsString('700.00', $html);
        $this->assertStringContainsString('200.00', $html);
        $this->assertStringContainsString('500.00', $html);
    }

    public function test_previous_period_dates_and_invalid_value_ignored(): void
    {
        $this->boot2();
        $this->get(route('app.reports.trial-balance', ['period' => 'custom', 'from' => '2027-03-01', 'to' => '2027-03-31', 'compare' => 'previous_period']))
            ->assertOk()->assertSee('2027-01-29')->assertSee('2027-02-28');
        $this->get(route('app.reports.trial-balance', ['period' => 'custom', 'from' => '2027-03-01', 'to' => '2027-03-31', 'compare' => 'bogus']))
            ->assertOk()->assertDontSee('Comparison with');
    }
}
