<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AmortizationSchedule;
use App\Models\Company;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * "Can you give me the code to record these entries" — 9,000 of prepaid rent
 * spread over 12 month-ends at 750. The command goes through the same schedule
 * and ledger posting as the screen, so the entries are real ledger entries
 * with the right description, not raw inserts.
 */
class CreateAmortizationScheduleCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-24 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function company(): array
    {
        $company = Company::create(['name' => 'Rent Co.', 'slug' => 'rent-co', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $prepaid = Account::create(['company_id' => $company->id, 'code' => '1350', 'name' => 'Prepaid Rent – Office', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true]);
        $rent = Account::create(['company_id' => $company->id, 'code' => '5105', 'name' => 'Rent Expense – Office', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);

        return [$company, $prepaid, $rent];
    }

    private function run9000(array $extra = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('amortization:create', array_merge([
            'company' => 'rent-co', 'balance_account' => '1350', 'target_account' => '5105', 'total' => '9000',
            '--title' => 'Office rent 2026', '--start' => '2026-01-31', '--periods' => 12,
        ], $extra));
    }

    public function test_without_apply_it_only_previews_and_writes_nothing(): void
    {
        $this->company();

        $this->run9000()->expectsOutputToContain('Preview only')->assertSuccessful();

        $this->assertSame(0, AmortizationSchedule::withoutGlobalScopes()->count());
        $this->assertSame(0, JournalEntry::withoutGlobalScopes()->where('source_type', 'amortization')->count());
    }

    public function test_apply_records_the_eleven_due_month_ends_with_the_description_and_leaves_december_to_run_itself(): void
    {
        [$company, $prepaid, $rent] = $this->company();

        $this->run9000(['--apply' => true])->assertSuccessful();

        $schedule = AmortizationSchedule::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(12, $schedule->entries()->count());
        $this->assertEqualsWithDelta(9000.0, (float) $schedule->entries()->sum('amount'), 0.001);
        $this->assertSame('active', $schedule->status);

        $entries = JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'amortization')->orderBy('entry_date')->with('lines')->get();
        $this->assertCount(11, $entries);
        $this->assertSame(
            ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30', '2026-07-31', '2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30'],
            $entries->map(fn ($e) => $e->entry_date->toDateString())->all(),
        );
        $this->assertSame('Office rent 2026 (1/12)', $entries->first()->description);
        $this->assertSame('Office rent 2026 (11/12)', $entries->last()->description);

        foreach ($entries as $entry) {
            $this->assertEqualsWithDelta(750.0, (float) $entry->lines->where('account_id', $rent->id)->sum('debit'), 0.001);
            $this->assertEqualsWithDelta(750.0, (float) $entry->lines->where('account_id', $prepaid->id)->sum('credit'), 0.001);
        }

        // December is not due yet; the morning job posts it on its date and closes the schedule.
        Carbon::setTestNow('2026-12-31 07:00:00');
        $this->artisan('amortization:post-due')->assertSuccessful();

        $this->assertSame(12, JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'amortization')->count());
        $this->assertSame('completed', $schedule->fresh()->status);
    }

    public function test_it_refuses_an_identical_schedule_unless_forced(): void
    {
        $this->company();
        $this->run9000(['--apply' => true])->assertSuccessful();

        $this->run9000(['--apply' => true])->expectsOutputToContain('already exists')->assertFailed();
        $this->assertSame(1, AmortizationSchedule::withoutGlobalScopes()->count());
        $this->assertSame(11, JournalEntry::withoutGlobalScopes()->where('source_type', 'amortization')->count());

        $this->run9000(['--apply' => true, '--force' => true])->assertSuccessful();
        $this->assertSame(2, AmortizationSchedule::withoutGlobalScopes()->count());
    }

    public function test_the_company_can_be_named_by_id_or_slug(): void
    {
        [$company] = $this->company();

        $this->run9000(['company' => (string) $company->id, '--apply' => true])->assertSuccessful();

        $this->assertSame(1, AmortizationSchedule::withoutGlobalScopes()->where('company_id', $company->id)->count());
    }

    public function test_the_company_can_be_named_by_its_exact_name_in_any_case(): void
    {
        [$company] = $this->company();

        $this->run9000(['company' => 'rent co.', '--apply' => true])->assertSuccessful();

        $this->assertSame(1, AmortizationSchedule::withoutGlobalScopes()->where('company_id', $company->id)->count());
    }

    public function test_a_name_shared_by_two_companies_is_refused_rather_than_guessed(): void
    {
        $this->company();
        Company::create(['name' => 'Rent Co.', 'slug' => 'rent-co-2', 'currency' => 'SAR']);

        $this->run9000(['company' => 'Rent Co.', '--apply' => true])->expectsOutputToContain('More than one company matches')->assertFailed();

        $this->assertSame(0, AmortizationSchedule::withoutGlobalScopes()->count());
    }

    public function test_bad_input_is_refused_and_writes_nothing(): void
    {
        [$company, $prepaid, $rent] = $this->company();

        $this->run9000(['company' => 'nobody', '--apply' => true])->expectsOutputToContain('No company found')->assertFailed();
        $this->run9000(['balance_account' => '9999', '--apply' => true])->expectsOutputToContain('No account with code "9999"')->assertFailed();
        $this->run9000(['balance_account' => '5105', 'target_account' => '1350', '--apply' => true])->expectsOutputToContain('not an asset account')->assertFailed();
        $this->run9000(['balance_account' => '1350', 'target_account' => '1350', '--apply' => true])->expectsOutputToContain('must be different')->assertFailed();
        $this->run9000(['--title' => '', '--apply' => true])->expectsOutputToContain('--title is required')->assertFailed();
        $this->run9000(['--start' => '2026-02-31', '--apply' => true])->expectsOutputToContain('--start is required')->assertFailed();
        $this->run9000(['--periods' => 1, '--apply' => true])->expectsOutputToContain('--periods')->assertFailed();
        $this->run9000(['total' => '0', '--apply' => true])->expectsOutputToContain('positive number')->assertFailed();
        $this->run9000(['--type' => 'whatever', '--apply' => true])->expectsOutputToContain('--type')->assertFailed();

        $rent->update(['is_active' => false]);
        $this->run9000(['--apply' => true])->expectsOutputToContain('is not active')->assertFailed();

        $this->assertSame(0, AmortizationSchedule::withoutGlobalScopes()->count());
    }

    public function test_a_locked_period_leaves_those_periods_unposted_to_retry_while_the_rest_post(): void
    {
        [$company] = $this->company();
        $company->update(['accounting_lock_date' => '2026-03-31']);

        $this->run9000(['--apply' => true])->expectsOutputToContain('Not posted — period 1')->assertSuccessful();

        $schedule = AmortizationSchedule::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(3, $schedule->entries()->whereNull('posted_at')->whereDate('period_date', '<=', '2026-03-31')->count());
        $this->assertSame(8, JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'amortization')->count());   // Apr–Nov

        // Once the lock moves, the daily run catches the three up.
        $company->update(['accounting_lock_date' => null]);
        $this->artisan('amortization:post-due')->assertSuccessful();
        $this->assertSame(11, JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('source_type', 'amortization')->count());
    }

    public function test_deferred_revenue_posts_the_other_way_round(): void
    {
        [$company] = $this->company();
        $deferred = Account::create(['company_id' => $company->id, 'code' => '2350', 'name' => 'Deferred Revenue', 'type' => 'liability', 'normal_balance' => 'credit', 'is_active' => true]);
        $revenue = Account::create(['company_id' => $company->id, 'code' => '4250', 'name' => 'Service Revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true]);

        $this->artisan('amortization:create', [
            'company' => 'rent-co', 'balance_account' => '2350', 'target_account' => '4250', 'total' => '1200',
            '--title' => 'Annual support', '--start' => '2026-11-30', '--periods' => 12, '--type' => 'deferred_revenue', '--apply' => true,
        ])->assertSuccessful();

        $entry = JournalEntry::withoutGlobalScopes()->where('source_type', 'amortization')->with('lines')->orderBy('entry_date')->first();
        $this->assertEqualsWithDelta(100.0, (float) $entry->lines->where('account_id', $deferred->id)->sum('debit'), 0.001);
        $this->assertEqualsWithDelta(100.0, (float) $entry->lines->where('account_id', $revenue->id)->sum('credit'), 0.001);
    }
}
