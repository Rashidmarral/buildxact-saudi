<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "I need to record these salaries as cash": paper payment vouchers for salaries
 * that were already paid in cash, written up on their voucher dates. The command
 * goes through the same expense model and ledger posting as the Expenses screen.
 */
class RecordCashExpensesCommandTest extends TestCase
{
    use RefreshDatabase;

    private const ISHFAQ = 'Ishfaq Munir Ahmad';
    private const NASIR = 'Muhammad Nasir Ghulam Farid';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-25 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: Company, 1: BankAccount, 2: ExpenseCategory} */
    private function company(string $slug = 'dynamic-co', float $cashOpening = 20000): array
    {
        $company = Company::create(['name' => 'Dynamic Co.', 'slug' => $slug, 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $salaries = Account::where('company_id', $company->id)->where('code', '5350')->firstOrFail();
        $category = ExpenseCategory::create(['company_id' => $company->id, 'name' => 'Salaries & Wages', 'linked_account_id' => $salaries->id, 'is_active' => true]);
        $cash = BankAccount::create(['company_id' => $company->id, 'name' => 'Cash in hand', 'type' => 'cash', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => $cashOpening]);

        return [$company, $cash, $category];
    }

    /** The seven vouchers that have a date, as the command takes them. */
    private function voucherRows(): array
    {
        return [
            '2026-02-02;'.self::ISHFAQ.';1800;Salary Month of January 2026',
            '2026-02-28;'.self::ISHFAQ.';960;Salary Month of February 2026',
            '2026-04-02;'.self::ISHFAQ.';1800;Salary Month of March 2026',
            '2026-05-01;'.self::ISHFAQ.';1800;Salary Month of April 2026',
            '2026-02-02;'.self::NASIR.';2702;Salary Month of January 2026',
            '2026-04-02;'.self::NASIR.';990;Salary Month of March 2026',
            '2026-05-01;'.self::NASIR.';2702;Salary Month of April 2026',
        ];
    }

    private function record(array $rows, array $extra = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('expenses:record-cash', array_merge([
            'company' => 'Dynamic Co.', '--cash-account' => 'Cash in hand', '--row' => $rows,
        ], $extra));
    }

    private function entryFor(Expense $expense): JournalEntry
    {
        return JournalEntry::withoutGlobalScopes()->where('source_type', 'expense')->where('source_id', $expense->id)->with('lines')->firstOrFail();
    }

    public function test_without_apply_it_only_previews_and_writes_nothing(): void
    {
        $this->company();

        $this->record($this->voucherRows())
            ->expectsOutputToContain('Preview only')
            ->expectsOutputToContain('12,754.00')   // the seven dated vouchers
            ->assertSuccessful();

        $this->assertSame(0, Expense::withoutGlobalScopes()->count());
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('source_type', 'expense')->count());
        $this->assertSame(0, BankAccount::withoutGlobalScopes()->whereNotNull('account_id')->count());   // not even the cash account's ledger account is created by a preview
    }

    public function test_apply_records_each_voucher_on_its_own_date_paid_from_cash(): void
    {
        [$company, $cash] = $this->company();

        $this->record($this->voucherRows(), ['--apply' => true])->expectsOutputToContain('Recorded 7 expense(s).')->assertSuccessful();

        $expenses = Expense::withoutGlobalScopes()->where('company_id', $company->id)->orderBy('expense_date')->orderBy('id')->get();
        $this->assertCount(7, $expenses);
        $this->assertEqualsWithDelta(12754.0, (float) $expenses->sum('gross_amount'), 0.001);

        $first = $expenses->first();
        $this->assertSame('2026-02-02', $first->expense_date->toDateString());
        $this->assertSame(self::ISHFAQ, $first->vendor_name);
        $this->assertSame('Salary Month of January 2026', $first->description);
        $this->assertSame('approved', $first->status);
        $this->assertSame($cash->id, $first->bank_account_id);
        $this->assertSame('exempt', $first->tax_category);
        $this->assertEqualsWithDelta(0.0, (float) $first->vat_amount, 0.001);
        $this->assertNull($first->employee_id);                       // never the employee-advance path
        $this->assertNotEmpty($first->expense_number);

        // The ledger entry is dated the voucher date: debit Salaries & Wages, credit Cash in hand.
        $entry = $this->entryFor($first);
        $this->assertSame('2026-02-02', $entry->entry_date->toDateString());
        $salaries = Account::where('company_id', $company->id)->where('code', '5350')->firstOrFail();
        $this->assertEqualsWithDelta(1800.0, (float) $entry->lines->where('account_id', $salaries->id)->sum('debit'), 0.001);
        $this->assertEqualsWithDelta(1800.0, (float) $entry->lines->where('account_id', $cash->fresh()->account_id)->sum('credit'), 0.001);
        $this->assertSame(2, $entry->lines->count());
        $advances = Account::where('company_id', $company->id)->where('code', '1280')->first();
        if ($advances) {
            $this->assertSame(0, $entry->lines->where('account_id', $advances->id)->count());
        }

        // The cash account went down by exactly what was paid out.
        $this->assertEqualsWithDelta(20000 - 12754, $cash->fresh()->currentBalance(), 0.001);
        $this->assertEqualsWithDelta(12754.0, (float) \App\Models\JournalEntryLine::where('account_id', $salaries->id)->sum('debit'), 0.001);
    }

    public function test_a_row_without_a_date_is_skipped_and_can_be_added_later(): void
    {
        [$company, $cash] = $this->company();
        $nasirFeb = ';'.self::NASIR.';2702;Salary Month of February 2026';

        $this->record([...$this->voucherRows(), $nasirFeb], ['--apply' => true])
            ->expectsOutputToContain('no date yet')->expectsOutputToContain('Recorded 7 expense(s).')->assertSuccessful();
        $this->assertSame(7, Expense::withoutGlobalScopes()->count());

        // The date turns up: run again with it filled in — only that one is recorded.
        $withDate = '2026-02-28;'.self::NASIR.';2702;Salary Month of February 2026';
        $this->record([...$this->voucherRows(), $withDate], ['--apply' => true])
            ->expectsOutputToContain('already recorded')->expectsOutputToContain('Recorded 1 expense(s).')->assertSuccessful();

        $this->assertSame(8, Expense::withoutGlobalScopes()->count());
        $this->assertEqualsWithDelta(15456.0, (float) Expense::withoutGlobalScopes()->sum('gross_amount'), 0.001);
        $this->assertEqualsWithDelta(20000 - 15456, $cash->fresh()->currentBalance(), 0.001);
    }

    public function test_running_the_same_command_twice_never_records_a_payment_twice(): void
    {
        $this->company();

        $this->record($this->voucherRows(), ['--apply' => true])->assertSuccessful();
        $this->record($this->voucherRows(), ['--apply' => true])->expectsOutputToContain('Recorded 0 expense(s).')->assertSuccessful();

        $this->assertSame(7, Expense::withoutGlobalScopes()->count());
        $this->assertSame(7, JournalEntry::withoutGlobalScopes()->where('source_type', 'expense')->count());
    }

    public function test_dates_inside_a_locked_period_are_refused_and_leave_nothing_behind(): void
    {
        [$company, $cash] = $this->company();
        $company->update(['accounting_lock_date' => '2026-03-01']);

        $this->record($this->voucherRows())->expectsOutputToContain('will be refused')->assertSuccessful();

        $this->record($this->voucherRows(), ['--apply' => true])->expectsOutputToContain('Recorded 4 expense(s).')->expectsOutputToContain('Not recorded')->assertFailed();

        // Only the April and May vouchers went in; the three February ones were refused, and nothing of them is left behind.
        $this->assertSame(4, Expense::withoutGlobalScopes()->count());
        $this->assertSame(4, JournalEntry::withoutGlobalScopes()->where('source_type', 'expense')->count());
        $this->assertSame(0, Expense::withoutGlobalScopes()->whereDate('expense_date', '<=', '2026-03-01')->count());

        // Once the lock date is moved, the same command picks up exactly the ones that were refused.
        $company->update(['accounting_lock_date' => null]);
        $this->record($this->voucherRows(), ['--apply' => true])->expectsOutputToContain('Recorded 3 expense(s).')->assertSuccessful();
        $this->assertSame(7, Expense::withoutGlobalScopes()->count());
    }

    public function test_bad_input_is_refused_before_anything_is_written(): void
    {
        $this->company();
        $good = '2026-02-02;'.self::ISHFAQ.';1800;Salary Month of January 2026';

        $this->record([$good, '02/02/2026;'.self::ISHFAQ.';1800;Dd/mm date'], ['--apply' => true])->expectsOutputToContain('not a real date')->assertFailed();
        $this->record([$good, '2026-02-30;'.self::ISHFAQ.';1800;Impossible date'], ['--apply' => true])->expectsOutputToContain('not a real date')->assertFailed();
        $this->record([$good, '2026-02-02;'.self::ISHFAQ.';abc;Not a number'], ['--apply' => true])->expectsOutputToContain('positive number')->assertFailed();
        $this->record([$good, '2026-02-02;'.self::ISHFAQ.';0;Zero'], ['--apply' => true])->expectsOutputToContain('positive number')->assertFailed();
        $this->record([$good, '2026-02-02;'.self::ISHFAQ.';1800'], ['--apply' => true])->expectsOutputToContain('expected 4 parts')->assertFailed();
        $this->record([$good, ';;1800;'], ['--apply' => true])->expectsOutputToContain('cannot be empty')->assertFailed();
        $this->record([$good, $good], ['--apply' => true])->expectsOutputToContain('same as row 1')->assertFailed();
        $this->record([$good], ['--apply' => true, '--cash-account' => 'Petty box'])->expectsOutputToContain('No cash or bank account named "Petty box"')->assertFailed();
        $this->record([$good], ['--apply' => true, '--category' => 'Nonsense'])->expectsOutputToContain('No active expense category named "Nonsense"')->assertFailed();
        $this->record([$good], ['--apply' => true, '--tax' => 'maybe'])->expectsOutputToContain('--tax must be one of')->assertFailed();
        $this->record([$good], ['--apply' => true, '--cash-account' => ''])->expectsOutputToContain('--cash-account is required')->assertFailed();
        $this->artisan('expenses:record-cash', ['company' => 'Nobody Ltd', '--cash-account' => 'Cash in hand', '--row' => [$good], '--apply' => true])->expectsOutputToContain('No company found')->assertFailed();
        $this->artisan('expenses:record-cash', ['company' => 'Dynamic Co.', '--cash-account' => 'Cash in hand', '--apply' => true])->expectsOutputToContain('Give at least one --row')->assertFailed();

        $this->assertSame(0, Expense::withoutGlobalScopes()->count());
    }

    public function test_the_preview_warns_when_the_cash_account_would_go_negative(): void
    {
        $this->company(cashOpening: 5000);

        $this->record($this->voucherRows())->expectsOutputToContain('would go negative')->assertSuccessful();
    }

    public function test_an_expense_taxed_at_15_percent_carries_its_vat_into_the_ledger(): void
    {
        [$company, $cash] = $this->company();

        $this->record(['2026-03-10;Corner Shop;115;Cleaning supplies'], ['--apply' => true, '--tax' => 'standard_15'])->assertSuccessful();

        $expense = Expense::withoutGlobalScopes()->firstOrFail();
        $this->assertEqualsWithDelta(100.0, (float) $expense->amount, 0.001);
        $this->assertEqualsWithDelta(15.0, (float) $expense->vat_amount, 0.001);
        $this->assertEqualsWithDelta(115.0, (float) $expense->gross_amount, 0.001);
        $entry = $this->entryFor($expense);
        $this->assertEqualsWithDelta(115.0, (float) $entry->lines->sum('credit'), 0.001);
        $this->assertEqualsWithDelta(115.0, (float) $entry->lines->sum('debit'), 0.001);
    }

    public function test_another_companys_account_with_the_same_name_is_never_touched(): void
    {
        [$company, $cash] = $this->company();
        [$other, $otherCash] = $this->company('other-co');
        $other->update(['name' => 'Other Co.']);

        $this->record($this->voucherRows(), ['--apply' => true])->assertSuccessful();

        $this->assertSame(0, Expense::withoutGlobalScopes()->where('company_id', $other->id)->count());
        $this->assertEqualsWithDelta(20000.0, $otherCash->fresh()->currentBalance(), 0.001);
    }
}
