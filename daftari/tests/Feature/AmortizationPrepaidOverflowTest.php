<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AmortizationSchedule;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Yard rent: 66,000 over 36 months, of which only 9,000 was paid in advance.
 * Each month draws on the prepaid until it runs out, the month it runs out is
 * split, and every later month is credited to Accrued Rent Payable.
 */
class AmortizationPrepaidOverflowTest extends TestCase
{
    use RefreshDatabase;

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

    /** @return array{0: Company, 1: Account, 2: Account, 3: Account} company, prepaid, expense, accrued */
    private function yard(bool $seedPrepaid = true): array
    {
        $company = Company::create(['name' => 'Yard Co.', 'slug' => 'yard-co', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $prepaid = Account::create(['company_id' => $company->id, 'code' => '9410', 'name' => 'Prepaid Rent – Yard', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true]);
        $rent = Account::create(['company_id' => $company->id, 'code' => '9510', 'name' => 'Rent Expense – Yard', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);
        $accrued = Account::create(['company_id' => $company->id, 'code' => '9610', 'name' => 'Accrued Rent Payable – Yard', 'type' => 'liability', 'normal_balance' => 'credit', 'is_active' => true]);

        if ($seedPrepaid) {
            // The 9,000 paid in advance: debit Prepaid Rent, credit Cash.
            app(LedgerPostingService::class)->post($company, 'test_seed', 1, 'Rent paid in advance', Carbon::parse('2026-02-15'), [
                ['account_id' => $prepaid->id, 'debit' => 9000], ['account_id' => Account::where('company_id', $company->id)->where('code', '1000')->value('id'), 'credit' => 9000],
            ]);
        }

        return [$company, $prepaid, $rent, $accrued];
    }

    private function create(array $extra = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('amortization:create', array_merge([
            'company' => 'Yard Co.', 'balance_account' => '9410', 'target_account' => '9510', 'total' => '66000',
            '--title' => 'Yard rent', '--start' => '2026-03-31', '--periods' => 36,
            '--prepaid-balance' => '9000', '--overflow-account' => '9610',
        ], $extra));
    }

    private function balance(Account $a): float
    {
        return round((float) JournalEntryLine::where('account_id', $a->id)->sum('debit') - (float) JournalEntryLine::where('account_id', $a->id)->sum('credit'), 2);
    }

    public function test_the_grid_matches_the_worked_example(): void
    {
        $grid = AmortizationSchedule::buildGrid(66000, 36, Carbon::parse('2026-03-31'), 9000);

        $this->assertCount(36, $grid);
        $this->assertSame('2026-03-31', $grid[0]['period_date']);
        $this->assertSame('2026-07-31', $grid[4]['period_date']);
        $this->assertSame('2029-02-28', $grid[35]['period_date']);

        foreach ([0, 1, 2, 3] as $i) {
            $this->assertSame(1833.33, $grid[$i]['amount']);
            $this->assertSame(0.0, $grid[$i]['overflow_amount']);        // months 1-4 come out of the prepaid
        }
        $this->assertSame(1833.33, $grid[4]['amount']);
        $this->assertSame(166.65, $grid[4]['overflow_amount']);          // month 5: 1,666.68 prepaid + 166.65 accrued
        foreach ([5, 6, 34] as $i) {
            $this->assertSame($grid[$i]['amount'], $grid[$i]['overflow_amount']);   // later months are all accrued
        }
        $this->assertSame(1833.45, $grid[35]['amount']);                 // month 36 takes the rounding remainder
        $this->assertEqualsWithDelta(66000.0, array_sum(array_column($grid, 'amount')), 0.001);
        $this->assertEqualsWithDelta(57000.0, array_sum(array_column($grid, 'overflow_amount')), 0.001);   // 66,000 less the 9,000 prepaid
    }

    public function test_the_grid_is_unchanged_without_a_prepaid_balance(): void
    {
        $grid = AmortizationSchedule::buildGrid(1000, 3, Carbon::parse('2026-01-31'));

        $this->assertSame([333.33, 333.33, 333.34], array_column($grid, 'amount'));
        $this->assertSame([0.0, 0.0, 0.0], array_column($grid, 'overflow_amount'));
    }

    public function test_apply_posts_the_nine_due_months_with_the_split_in_month_five(): void
    {
        [$company, $prepaid, $rent, $accrued] = $this->yard();

        $this->create(['--apply' => true])->assertSuccessful();

        $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'amortization')->orderBy('entry_date')->with('lines')->get();
        $this->assertCount(9, $entries);   // Mar–Nov; December is not due yet
        $this->assertSame('Yard rent (1/36)', $entries[0]->description);

        // Month 1: plain prepaid.
        $this->assertCount(2, $entries[0]->lines);
        $this->assertEqualsWithDelta(1833.33, (float) $entries[0]->lines->where('account_id', $prepaid->id)->sum('credit'), 0.001);

        // Month 5 (31 Jul): Dr Rent 1,833.33 / Cr Prepaid 1,666.68 / Cr Accrued 166.65.
        $m5 = $entries[4];
        $this->assertSame('2026-07-31', $m5->entry_date->toDateString());
        $this->assertCount(3, $m5->lines);
        $this->assertEqualsWithDelta(1833.33, (float) $m5->lines->where('account_id', $rent->id)->sum('debit'), 0.001);
        $this->assertEqualsWithDelta(1666.68, (float) $m5->lines->where('account_id', $prepaid->id)->sum('credit'), 0.001);
        $this->assertEqualsWithDelta(166.65, (float) $m5->lines->where('account_id', $accrued->id)->sum('credit'), 0.001);
        $this->assertEqualsWithDelta((float) $m5->lines->sum('debit'), (float) $m5->lines->sum('credit'), 0.001);

        // Month 6 (31 Aug): all accrued, no zero line against the prepaid.
        $m6 = $entries[5];
        $this->assertCount(2, $m6->lines);
        $this->assertEqualsWithDelta(1833.33, (float) $m6->lines->where('account_id', $accrued->id)->sum('credit'), 0.001);
        $this->assertSame(0, $m6->lines->where('account_id', $prepaid->id)->count());

        // Balances after month 9 match the worked example: prepaid used up, accrued 7,499.97.
        $this->assertEqualsWithDelta(0.0, $this->balance($prepaid), 0.001);
        $this->assertEqualsWithDelta(-7499.97, $this->balance($accrued), 0.001);
    }

    public function test_running_to_the_end_expenses_exactly_66000_and_closes_the_schedule(): void
    {
        [$company, $prepaid, $rent, $accrued] = $this->yard();
        $this->create(['--apply' => true])->assertSuccessful();

        Carbon::setTestNow('2029-03-01 07:00:00');
        $this->artisan('amortization:post-due')->assertSuccessful();

        $schedule = AmortizationSchedule::withoutGlobalScopes()->firstOrFail();
        $this->assertSame('completed', $schedule->status);
        $this->assertSame(36, JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'amortization')->count());
        $this->assertEqualsWithDelta(66000.0, $this->balance($rent), 0.001);
        $this->assertEqualsWithDelta(0.0, $this->balance($prepaid), 0.001);
        $this->assertEqualsWithDelta(-57000.0, $this->balance($accrued), 0.001);   // 66,000 less 9,000, before any instalment is paid

        $last = JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'amortization')->orderByDesc('entry_date')->with('lines')->first();
        $this->assertSame('2029-02-28', $last->entry_date->toDateString());
        $this->assertEqualsWithDelta(1833.45, (float) $last->lines->where('account_id', $rent->id)->sum('debit'), 0.001);
    }

    public function test_paying_an_instalment_is_a_separate_entry_that_clears_the_accrual(): void
    {
        [$company, $prepaid, $rent, $accrued] = $this->yard();
        $this->create(['--apply' => true])->assertSuccessful();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();

        app(LedgerPostingService::class)->post($company, 'test_seed', 2, 'Instalment 3', Carbon::parse('2026-11-11'), [
            ['account_id' => $accrued->id, 'debit' => 6000], ['account_id' => $cash->id, 'credit' => 6000],
        ]);

        $this->assertEqualsWithDelta(-1499.97, $this->balance($accrued), 0.001);   // 7,499.97 accrued less the 6,000 paid
    }

    public function test_the_preview_shows_the_split_and_writes_nothing(): void
    {
        $this->yard();

        $this->create()->expectsOutputToContain('166.65')->expectsOutputToContain('Preview only')->assertSuccessful();

        $this->assertSame(0, AmortizationSchedule::withoutGlobalScopes()->count());
    }

    public function test_the_preview_warns_when_the_prepaid_account_holds_less_than_stated(): void
    {
        $this->yard(seedPrepaid: false);

        $this->create()->expectsOutputToContain('would go negative')->assertSuccessful();
    }

    public function test_bad_overflow_input_is_refused_and_writes_nothing(): void
    {
        [, , $rent] = $this->yard();

        $this->create(['--overflow-account' => null, '--apply' => true])->expectsOutputToContain('go together')->assertFailed();
        $this->create(['--prepaid-balance' => null, '--apply' => true])->expectsOutputToContain('go together')->assertFailed();
        $this->create(['--prepaid-balance' => '70000', '--apply' => true])->expectsOutputToContain('cannot be more than the total')->assertFailed();
        $this->create(['--prepaid-balance' => '0', '--apply' => true])->expectsOutputToContain('positive number')->assertFailed();
        $this->create(['--overflow-account' => '9510', '--apply' => true])->expectsOutputToContain('not a liability account')->assertFailed();
        $this->create(['--overflow-account' => '1000', '--apply' => true])->expectsOutputToContain('not a liability account')->assertFailed();
        $this->create(['--overflow-account' => '9999', '--apply' => true])->expectsOutputToContain('No account with code "9999"')->assertFailed();
        // A properly set-up deferred revenue schedule (liability → revenue) still cannot take a split.
        $this->create(['--type' => 'deferred_revenue', 'balance_account' => '9610', 'target_account' => '4000', '--apply' => true])->expectsOutputToContain('only apply to a prepaid_expense')->assertFailed();

        $this->assertSame(0, AmortizationSchedule::withoutGlobalScopes()->count());
    }

    public function test_an_identical_split_schedule_is_refused_but_a_plain_one_is_not_confused_with_it(): void
    {
        $this->yard();
        $this->create(['--apply' => true])->assertSuccessful();

        $this->create(['--apply' => true])->expectsOutputToContain('already exists')->assertFailed();
        $this->assertSame(1, AmortizationSchedule::withoutGlobalScopes()->count());

        // The same accounts and total without the split are a different schedule.
        $this->create(['--prepaid-balance' => null, '--overflow-account' => null])->assertSuccessful();
    }

    public function test_the_schedule_page_shows_how_a_split_period_was_divided(): void
    {
        [$company] = $this->yard();
        $user = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->create(['--apply' => true])->assertSuccessful();
        $schedule = AmortizationSchedule::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($user)->get(route('app.amortization-schedules.show', $schedule))
            ->assertOk()->assertSee('1,666.68')->assertSee('166.65')->assertSee('Accrued Rent Payable');
    }

    public function test_merging_the_accrued_account_repoints_the_schedule(): void
    {
        [$company, , , $accrued] = $this->yard();
        $this->create(['--apply' => true])->assertSuccessful();
        $other = Account::create(['company_id' => $company->id, 'code' => '9620', 'name' => 'Accrued Rent Payable – Other', 'type' => 'liability', 'normal_balance' => 'credit', 'is_active' => true]);
        $user = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $service = app(\App\Services\Accounting\AccountRetirementService::class);
        $service->merge($company, [$accrued->id], $other->id, $user->id);

        $this->assertSame($other->id, AmortizationSchedule::withoutGlobalScopes()->firstOrFail()->overflow_account_id);
    }
}
