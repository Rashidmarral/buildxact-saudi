<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetCopyTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $c = Company::create(['name' => 'Bud Co', 'slug' => 'bud-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($c->id);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);
        $expense = Account::where('company_id', $c->id)->where('type', 'expense')->orderBy('code')->get();

        return [$c, $u, $expense[0], $expense[1]];
    }

    private function budget(Company $c, int $year, array $lines, ?int $cc = null): Budget
    {
        $b = Budget::create(['company_id' => $c->id, 'name' => 'Ops', 'fiscal_year' => $year, 'cost_center_id' => $cc, 'status' => 'active']);
        foreach ($lines as [$account, $amount, $months]) {
            BudgetLine::create(['budget_id' => $b->id, 'account_id' => $account->id, 'amount' => $amount, 'monthly_amounts' => $months]);
        }

        return $b;
    }

    public function test_copy_creates_a_draft_for_the_new_year_with_adjusted_amounts_and_scaled_phasing(): void
    {
        [$c, , $a1, $a2] = $this->world();
        $months = array_merge(array_fill(0, 11, 100.00), [100.00]);                       // 1,200 a year
        $src = $this->budget($c, 2026, [[$a1, 1200, $months], [$a2, 5000, null]]);

        $this->post(route('app.budgets.copy', $src), ['fiscal_year' => 2027, 'percent_change' => 10, 'keep_phasing' => '1'])->assertRedirect();

        $copy = Budget::where('fiscal_year', 2027)->firstOrFail();
        $this->assertSame('draft', $copy->status);
        $this->assertSame('Ops (2027)', $copy->name);
        $this->assertEquals(1320.0, (float) $copy->lines->firstWhere('account_id', $a1->id)->amount);
        $this->assertEquals(5500.0, (float) $copy->lines->firstWhere('account_id', $a2->id)->amount);

        $phased = $copy->lines->firstWhere('account_id', $a1->id)->monthly_amounts;
        $this->assertCount(12, $phased);
        $this->assertEquals(1320.0, round(array_sum($phased), 2));
        $this->assertNull($copy->lines->firstWhere('account_id', $a2->id)->monthly_amounts);
        $this->assertSame(2, Budget::where('fiscal_year', 2026)->first()->lines->count(), 'source untouched');
    }

    public function test_copy_can_drop_the_phasing(): void
    {
        [$c, , $a1] = $this->world();
        $src = $this->budget($c, 2026, [[$a1, 1200, array_fill(0, 12, 100.00)]]);

        $this->post(route('app.budgets.copy', $src), ['fiscal_year' => 2027, 'keep_phasing' => '0'])->assertRedirect();

        $this->assertNull(Budget::where('fiscal_year', 2027)->first()->lines->first()->monthly_amounts);
    }

    public function test_copy_refuses_a_year_that_already_has_a_budget_in_the_same_scope(): void
    {
        [$c, , $a1] = $this->world();
        $src = $this->budget($c, 2026, [[$a1, 100, null]]);
        $this->budget($c, 2027, [[$a1, 50, null]]);

        $this->post(route('app.budgets.copy', $src), ['fiscal_year' => 2027])->assertSessionHasErrors('fiscal_year');
        $this->assertSame(1, Budget::where('fiscal_year', 2027)->count());
    }

    public function test_a_cost_center_budget_copies_into_the_same_cost_center_and_other_scopes_dont_clash(): void
    {
        [$c, , $a1] = $this->world();
        $cc = CostCenter::create(['company_id' => $c->id, 'code' => 'RUH', 'name' => 'Riyadh', 'is_active' => true]);
        $this->budget($c, 2027, [[$a1, 50, null]]);                                        // company-wide 2027 exists
        $src = $this->budget($c, 2026, [[$a1, 100, null]], $cc->id);

        $this->post(route('app.budgets.copy', $src), ['fiscal_year' => 2027])->assertRedirect();

        $this->assertSame($cc->id, Budget::where('fiscal_year', 2027)->where('cost_center_id', $cc->id)->firstOrFail()->cost_center_id);
    }

    public function test_lines_on_inactive_accounts_are_left_out_and_reported(): void
    {
        [$c, , $a1, $a2] = $this->world();
        $src = $this->budget($c, 2026, [[$a1, 100, null], [$a2, 200, null]]);
        $a2->update(['is_active' => false]);

        $this->post(route('app.budgets.copy', $src), ['fiscal_year' => 2027])->assertRedirect()->assertSessionHas('status');

        $copy = Budget::where('fiscal_year', 2027)->firstOrFail();
        $this->assertSame([$a1->id], $copy->lines->pluck('account_id')->all());
        $this->assertStringContainsString('1', session('status'));
    }

    public function test_another_companys_budget_cannot_be_copied(): void
    {
        [, , $a1] = $this->world();
        $other = Company::create(['name' => 'Other', 'slug' => 'oth-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $theirs = Budget::create(['company_id' => $other->id, 'name' => 'Theirs', 'fiscal_year' => 2026, 'status' => 'active']);

        $this->post(route('app.budgets.copy', $theirs), ['fiscal_year' => 2027])->assertNotFound();
    }
}
