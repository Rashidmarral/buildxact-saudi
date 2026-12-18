<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseCategoryLimitTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(?float $limit): array
    {
        $company = Company::create(['name' => 'Lim Co.', 'slug' => 'lim-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $this->actingAs(User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']));
        $cat = ExpenseCategory::create(['company_id' => $company->id, 'name' => 'Fuel', 'monthly_limit' => $limit]);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 5000, 'is_active' => true]);

        return [$company, $cat, $bank];
    }

    private function spend($cat, $bank, float $amount, string $date = '2026-03-10')
    {
        return $this->post(route('app.expenses.store'), [
            'bank_account_id' => $bank->id, 'expense_category_id' => $cat->id, 'vendor_name' => 'Station', 'gross_amount' => $amount,
            'tax_category' => 'zero_rated', 'expense_date' => $date,
        ]);
    }

    public function test_it_warns_but_still_saves_when_the_month_passes_the_limit(): void
    {
        [, $cat, $bank] = $this->setUpAll(500);

        $this->spend($cat, $bank, 300)->assertSessionMissing('warning');
        $this->spend($cat, $bank, 300)->assertSessionHas('warning');

        $this->assertSame(2, Expense::count());
    }

    public function test_the_warning_names_the_category_and_the_figures(): void
    {
        [, $cat, $bank] = $this->setUpAll(500);

        $this->spend($cat, $bank, 600);

        $this->assertStringContainsString('Fuel spending is 600.00 this month, over its limit of 500.00.', session('warning'));
    }

    public function test_other_months_do_not_count_and_a_category_without_a_limit_never_warns(): void
    {
        [, $cat, $bank] = $this->setUpAll(500);
        $this->spend($cat, $bank, 450, '2026-02-10');
        $this->spend($cat, $bank, 450, '2026-03-10')->assertSessionMissing('warning');

        $none = ExpenseCategory::create(['company_id' => $cat->company_id, 'name' => 'Misc']);
        $this->spend($none, $bank, 9000)->assertSessionMissing('warning');
    }

    public function test_the_limit_is_set_on_the_category_form(): void
    {
        [, $cat] = $this->setUpAll(null);

        $this->put(route('app.expense-categories.update', $cat), ['name' => 'Fuel', 'monthly_limit' => 750])->assertSessionDoesntHaveErrors();
        $this->assertEquals(750, $cat->fresh()->monthly_limit);

        $this->get(route('app.expense-categories.edit', $cat))->assertSee('Monthly spending limit');
    }
}
