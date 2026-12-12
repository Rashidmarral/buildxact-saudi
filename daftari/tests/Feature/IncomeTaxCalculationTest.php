<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\IncomeTaxCalculation;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * External accounts review finding (EX-19/CJE-09): "Owner is Pakistani
 * (non-Saudi, non-GCC): corporate income tax at 20% of adjusted profit,
 * not zakat." The app had a Zakat calculator but nothing for a non-
 * Saudi/non-GCC-owned company's actual tax base. Mirrors
 * ZakatLockedToGlTest's own coverage: the profit figure is always
 * recomputed server-side from the real ledger, never trusted from the
 * request.
 */
class IncomeTaxCalculationTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwnerWithProfit(float $revenue, float $expense = 0): array
    {
        $company = Company::create(['name' => 'Income Tax Co.', 'slug' => 'inctax-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $revenueAccount = Account::where('company_id', $company->id)->where('type', 'revenue')->first();
        $expenseAccount = Account::where('company_id', $company->id)->where('type', 'expense')->first();
        $cashAccount = Account::where('company_id', $company->id)->where('type', 'asset')->first();

        $entry = JournalEntry::create([
            'company_id' => $company->id, 'entry_number' => 'JE-'.uniqid(), 'entry_date' => now()->subDay()->toDateString(),
            'source_type' => 'manual', 'source_id' => 1, 'description' => 'Revenue',
        ]);
        JournalEntryLine::create(['journal_entry_id' => $entry->id, 'account_id' => $cashAccount->id, 'debit' => $revenue, 'credit' => 0]);
        JournalEntryLine::create(['journal_entry_id' => $entry->id, 'account_id' => $revenueAccount->id, 'debit' => 0, 'credit' => $revenue]);

        if ($expense > 0) {
            $expenseEntry = JournalEntry::create([
                'company_id' => $company->id, 'entry_number' => 'JE-'.uniqid(), 'entry_date' => now()->subDay()->toDateString(),
                'source_type' => 'manual', 'source_id' => 2, 'description' => 'Expense',
            ]);
            JournalEntryLine::create(['journal_entry_id' => $expenseEntry->id, 'account_id' => $expenseAccount->id, 'debit' => $expense, 'credit' => 0]);
            JournalEntryLine::create(['journal_entry_id' => $expenseEntry->id, 'account_id' => $cashAccount->id, 'debit' => 0, 'credit' => $expense]);
        }

        return [$company, $owner];
    }

    public function test_a_wholly_foreign_owned_companys_tax_is_20_percent_of_profit(): void
    {
        [, $owner] = $this->makeOwnerWithProfit(500000, 300000);

        $this->actingAs($owner)->post(route('app.income-tax.store'), [
            'period_end_date' => now()->toDateString(),
            'non_saudi_ownership_percent' => 100,
        ])->assertSessionDoesntHaveErrors();

        $calculation = IncomeTaxCalculation::latest('id')->first();
        $this->assertSame(200000.0, (float) $calculation->profit_before_tax);
        $this->assertSame(200000.0, (float) $calculation->taxable_profit);
        $this->assertEqualsWithDelta(200000 * 0.20, (float) $calculation->tax_due, 0.01);
    }

    public function test_a_tampered_profit_figure_in_the_request_is_ignored_in_favor_of_the_real_ledger_figure(): void
    {
        [, $owner] = $this->makeOwnerWithProfit(500000, 300000);

        $this->actingAs($owner)->post(route('app.income-tax.store'), [
            'period_end_date' => now()->toDateString(),
            'non_saudi_ownership_percent' => 100,
            'profit_before_tax' => 999999999,
        ])->assertSessionDoesntHaveErrors();

        $calculation = IncomeTaxCalculation::latest('id')->first();
        $this->assertSame(200000.0, (float) $calculation->profit_before_tax);
    }

    public function test_partial_ownership_only_taxes_that_share_of_profit(): void
    {
        [, $owner] = $this->makeOwnerWithProfit(500000, 300000);

        $this->actingAs($owner)->post(route('app.income-tax.store'), [
            'period_end_date' => now()->toDateString(),
            'non_saudi_ownership_percent' => 40,
        ])->assertSessionDoesntHaveErrors();

        $calculation = IncomeTaxCalculation::latest('id')->first();
        // 200,000 taxable x 40% ownership x 20% rate = 16,000
        $this->assertEqualsWithDelta(16000.0, (float) $calculation->tax_due, 0.01);
    }

    public function test_disallowed_expenses_and_other_adjustments_change_the_taxable_profit(): void
    {
        [, $owner] = $this->makeOwnerWithProfit(500000, 300000);

        $this->actingAs($owner)->post(route('app.income-tax.store'), [
            'period_end_date' => now()->toDateString(),
            'non_saudi_ownership_percent' => 100,
            'disallowed_expenses' => 50000,
            'other_adjustments' => -10000,
        ])->assertSessionDoesntHaveErrors();

        $calculation = IncomeTaxCalculation::latest('id')->first();
        // 200,000 + 50,000 - 10,000 = 240,000
        $this->assertSame(240000.0, (float) $calculation->taxable_profit);
        $this->assertEqualsWithDelta(240000 * 0.20, (float) $calculation->tax_due, 0.01);
    }

    public function test_adjustments_never_push_taxable_profit_below_zero(): void
    {
        [, $owner] = $this->makeOwnerWithProfit(100000, 90000);

        $this->actingAs($owner)->post(route('app.income-tax.store'), [
            'period_end_date' => now()->toDateString(),
            'non_saudi_ownership_percent' => 100,
            'other_adjustments' => -50000,
        ])->assertSessionDoesntHaveErrors();

        $calculation = IncomeTaxCalculation::latest('id')->first();
        $this->assertSame(0.0, (float) $calculation->taxable_profit);
        $this->assertSame(0.0, (float) $calculation->tax_due);
    }

    public function test_the_create_form_shows_the_same_ledger_derived_figure_the_store_action_will_use(): void
    {
        [, $owner] = $this->makeOwnerWithProfit(150000, 50000);

        $response = $this->actingAs($owner)->get(route('app.income-tax.create'));

        $response->assertOk();
        $response->assertSee('100,000.00', false);
        $response->assertDontSee('name="profit_before_tax"', false);
    }

    public function test_show_and_destroy_and_pdf_all_work(): void
    {
        [, $owner] = $this->makeOwnerWithProfit(500000, 300000);
        $this->actingAs($owner)->post(route('app.income-tax.store'), [
            'period_end_date' => now()->toDateString(),
            'non_saudi_ownership_percent' => 100,
        ]);
        $calculation = IncomeTaxCalculation::latest('id')->first();

        $this->actingAs($owner)->get(route('app.income-tax.show', $calculation))->assertOk();
        $this->actingAs($owner)->get(route('app.income-tax.pdf', $calculation))->assertOk();
        $this->actingAs($owner)->delete(route('app.income-tax.destroy', $calculation))->assertRedirect(route('app.income-tax.index'));
        $this->assertNull(IncomeTaxCalculation::find($calculation->id));
    }
}
