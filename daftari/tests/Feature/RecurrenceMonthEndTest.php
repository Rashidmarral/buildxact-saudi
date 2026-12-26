<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\RecurringBill;
use App\Models\RecurringExpense;
use App\Models\RecurringInvoice;
use App\Models\RecurringJournalEntry;
use App\Models\RecurringPaymentVoucher;
use App\Support\RecurrenceDate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Feature request: "Recurring/scheduled journal entries" — for things like
 * monthly depreciation or accruals that repeat on a schedule, mirroring
 * how Recurring Invoices already work. journals:generate-recurring posts
 * a real JournalEntry (via LedgerPostingService::postManual(), so it gets
 * the same balance/period-lock validation as a hand-entered manual entry)
 * for every active recurrence whose next_run_date has arrived, then
 * advances it.
 */
class RecurrenceMonthEndTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(array $overrides = []): Company
    {
        $company = Company::create(array_merge([
            'name' => 'Recurring JE Co.', 'slug' => 'recurring-je-'.uniqid(),
        ], $overrides));

        Account::seedSystemAccounts($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    /** Walks a schedule forward $n steps and returns the dates it lands on. */
    private function walk(string $start, string $frequency, int $n): array
    {
        $dates = [];
        $date = Carbon::parse($start);
        for ($i = 0; $i < $n; $i++) {
            $dates[] = $date->toDateString();
            $date = RecurrenceDate::next($date, $frequency, Carbon::parse($start));
        }

        return $dates;
    }

    public function test_a_monthly_schedule_starting_on_the_31st_lands_on_each_month_end(): void
    {
        $this->assertSame(
            ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30', '2026-07-31', '2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30', '2026-12-31'],
            $this->walk('2026-01-31', 'monthly', 12),
        );
    }

    public function test_a_start_on_the_30th_or_29th_also_recovers_after_february(): void
    {
        $this->assertSame(['2026-01-30', '2026-02-28', '2026-03-30', '2026-04-30'], $this->walk('2026-01-30', 'monthly', 4));
        $this->assertSame(['2028-01-29', '2028-02-29', '2028-03-29'], $this->walk('2028-01-29', 'monthly', 3));   // leap year keeps the 29th
        $this->assertSame(['2027-01-29', '2027-02-28', '2027-03-29'], $this->walk('2027-01-29', 'monthly', 3));
    }

    public function test_quarterly_and_yearly_keep_the_anchor_day(): void
    {
        $this->assertSame(['2026-11-30', '2027-02-28', '2027-05-30', '2027-08-30'], $this->walk('2026-11-30', 'quarterly', 4));
        $this->assertSame(['2028-02-29', '2029-02-28', '2030-02-28'], $this->walk('2028-02-29', 'yearly', 3));
    }

    public function test_an_ordinary_day_and_weekly_schedules_are_unchanged(): void
    {
        $this->assertSame(['2026-01-15', '2026-02-15', '2026-03-15'], $this->walk('2026-01-15', 'monthly', 3));
        $this->assertSame(['2026-01-28', '2026-02-28', '2026-03-28'], $this->walk('2026-01-28', 'monthly', 3));
        $this->assertSame(['2026-01-31', '2026-02-07', '2026-02-14'], $this->walk('2026-01-31', 'weekly', 3));
    }

    public function test_every_recurring_model_uses_the_same_month_end_rule(): void
    {
        $from = Carbon::parse('2026-01-31');
        foreach ([RecurringJournalEntry::class, RecurringExpense::class, RecurringInvoice::class, RecurringBill::class, RecurringPaymentVoucher::class] as $class) {
            $model = new $class(['frequency' => 'monthly', 'start_date' => '2026-01-31']);

            $this->assertSame('2026-02-28', $model->nextRunDateAfter($from)->toDateString(), $class);
            $this->assertSame('2026-03-31', $model->nextRunDateAfter(Carbon::parse('2026-02-28'))->toDateString(), $class);
        }
    }

    public function test_a_recurring_journal_started_on_the_31st_posts_twelve_month_end_entries(): void
    {
        $company = $this->makeCompany();
        $rent = Account::where('company_id', $company->id)->where('type', 'expense')->first();
        $prepaid = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $recurring = RecurringJournalEntry::create([
            'company_id' => $company->id, 'title' => 'Rent amortisation', 'frequency' => 'monthly',
            'start_date' => '2026-01-31', 'next_run_date' => '2026-01-31', 'end_date' => '2026-12-31', 'status' => 'active',
        ]);
        $recurring->lines()->createMany([
            ['account_id' => $rent->id, 'debit' => 750, 'credit' => 0],
            ['account_id' => $prepaid->id, 'debit' => 0, 'credit' => 750],
        ]);

        for ($i = 0; $i < 14 && $recurring->fresh()->status === 'active'; $i++) {
            $recurring->fresh()->load('lines', 'company')->generateEntry();
        }

        $dates = JournalEntry::where('company_id', $company->id)->where('description', 'Rent amortisation')->orderBy('entry_date')->get()
            ->map(fn ($e) => $e->entry_date->toDateString())->all();

        $this->assertCount(12, $dates);
        $this->assertSame('2026-02-28', $dates[1]);
        $this->assertSame('2026-12-31', $dates[11]);
        $this->assertSame('completed', $recurring->fresh()->status);
        $this->assertEqualsWithDelta(9000.0, (float) JournalEntry::where('company_id', $company->id)->where('description', 'Rent amortisation')->with('lines')->get()->sum(fn ($e) => $e->lines->sum('debit')), 0.01);
    }
}
