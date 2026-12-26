<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Support\Money;
use Carbon\Carbon;
use Database\Seeders\ManualJournalEntryExpenseBackfillSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Write a script to insert historical Manual Journal Entries (where the
 * source is 'Manual' and the debit is an Expense) into the expenses
 * table so they show up in the Expense tab. Do NOT create new General
 * Ledger entries. Link them using a linked_journal_entry_id."
 */
class ManualJournalEntryExpenseBackfillSeederTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    public function test_it_creates_an_expense_row_for_a_manual_entrys_expense_debit_line_without_a_new_journal_entry(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $operatingExpenses = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        $entry = app(LedgerPostingService::class)->postManual($company, 'Fuel paid in cash', Carbon::parse('2026-05-10'), [
            ['account_id' => $operatingExpenses->id, 'debit' => 450, 'memo' => 'Fuel stop'],
            ['account_id' => $cash->id, 'credit' => 450],
        ]);

        $journalCountBefore = JournalEntry::where('company_id', $company->id)->count();

        (new ManualJournalEntryExpenseBackfillSeeder)->run();

        $this->assertSame($journalCountBefore, JournalEntry::where('company_id', $company->id)->count(), 'The backfill must never create a new journal entry.');

        $expense = Expense::where('company_id', $company->id)->where('linked_journal_entry_id', $entry->id)->first();
        $this->assertNotNull($expense);
        $this->assertSame($operatingExpenses->id, $expense->account_id);
        $this->assertSame(450.0, (float) $expense->gross_amount);
        $this->assertSame('approved', $expense->status);
        $this->assertSame('2026-05-10', $expense->expense_date->format('Y-m-d'));
        $this->assertSame('Fuel stop', $expense->vendor_name);
    }

    public function test_reseeding_does_not_duplicate(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $operatingExpenses = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'Fuel paid in cash', Carbon::parse('2026-05-10'), [
            ['account_id' => $operatingExpenses->id, 'debit' => 450],
            ['account_id' => $cash->id, 'credit' => 450],
        ]);

        (new ManualJournalEntryExpenseBackfillSeeder)->run();
        (new ManualJournalEntryExpenseBackfillSeeder)->run();

        $this->assertSame(1, Expense::where('company_id', $company->id)->count());
    }

    public function test_a_manual_entry_with_no_expense_debit_line_is_skipped(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $bank = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'Transfer between accounts', Carbon::parse('2026-05-10'), [
            ['account_id' => $bank->id, 'debit' => 1000],
            ['account_id' => $cash->id, 'credit' => 1000],
        ]);

        (new ManualJournalEntryExpenseBackfillSeeder)->run();

        $this->assertSame(0, Expense::where('company_id', $company->id)->count());
    }

    public function test_a_manual_entry_with_two_expense_debit_lines_backfills_two_expense_rows(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $operatingExpenses = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();
        $maintenance = Account::where('company_id', $company->id)->where('code', '5150')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        $entry = app(LedgerPostingService::class)->postManual($company, 'Split payment', Carbon::parse('2026-05-10'), [
            ['account_id' => $operatingExpenses->id, 'debit' => 300],
            ['account_id' => $maintenance->id, 'debit' => 200],
            ['account_id' => $cash->id, 'credit' => 500],
        ]);

        (new ManualJournalEntryExpenseBackfillSeeder)->run();

        $this->assertSame(2, Expense::where('company_id', $company->id)->where('linked_journal_entry_id', $entry->id)->count());
    }

    public function test_the_backfilled_expense_shows_up_on_the_expense_tab(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $operatingExpenses = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'Fuel paid in cash', Carbon::parse('2026-05-10'), [
            ['account_id' => $operatingExpenses->id, 'debit' => 450, 'memo' => 'Fuel Depot'],
            ['account_id' => $cash->id, 'credit' => 450],
        ]);

        (new ManualJournalEntryExpenseBackfillSeeder)->run();

        $this->actingAs($owner)->get(route('app.expenses.index'))
            ->assertOk()->assertSee($operatingExpenses->label())->assertSee(Money::format(450));
    }

    public function test_updating_a_backfilled_expense_does_not_post_a_second_journal_entry(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        $operatingExpenses = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'Fuel paid in cash', Carbon::parse('2026-05-10'), [
            ['account_id' => $operatingExpenses->id, 'debit' => 450],
            ['account_id' => $cash->id, 'credit' => 450],
        ]);
        (new ManualJournalEntryExpenseBackfillSeeder)->run();
        $expense = Expense::where('company_id', $company->id)->firstOrFail();
        $journalCountBefore = JournalEntry::where('company_id', $company->id)->count();

        $this->actingAs($owner)->put(route('app.expenses.update', $expense), [
            'vendor_name' => 'Updated vendor', 'gross_amount' => 450, 'tax_category' => 'zero_rated', 'expense_date' => '2026-05-10',
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame($journalCountBefore, JournalEntry::where('company_id', $company->id)->count());
        $this->assertSame('Updated vendor', $expense->fresh()->vendor_name);
        $this->assertSame(0, JournalEntry::where('company_id', $company->id)->where('source_type', 'expense')->where('source_id', $expense->id)->count());
    }
}
