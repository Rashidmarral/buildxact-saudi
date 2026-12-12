<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AmortizationSchedule;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AmortizationAndAutoReversalTest extends TestCase
{
    use RefreshDatabase;

    private function setUpUser(): array
    {
        $company = Company::create(['name' => 'AM Co.', 'slug' => 'am-'.uniqid(), 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return [$company, User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active'])];
    }

    private function acct(Company $c, string $type, string $code): Account
    {
        return Account::create(['company_id' => $c->id, 'code' => $code, 'name' => $code.' acct', 'type' => $type, 'normal_balance' => in_array($type, ['asset', 'expense']) ? 'debit' : 'credit', 'is_active' => true]);
    }

    private function payload(Company $c, array $over = []): array
    {
        return $over + [
            'type' => 'prepaid_expense', 'title' => 'Insurance', 'total_amount' => '1000.00',
            'start_date' => '2026-01-01', 'periods' => 3,
            'balance_account_id' => $this->acct($c, 'asset', 'P-'.uniqid())->id,
            'target_account_id' => $this->acct($c, 'expense', 'E-'.uniqid())->id,
        ];
    }

    public function test_grid_puts_the_rounding_remainder_on_the_last_period(): void
    {
        $grid = AmortizationSchedule::buildGrid(1000.00, 3, Carbon::parse('2026-01-31'));
        $this->assertSame([333.33, 333.33, 333.34], array_column($grid, 'amount'));
        $this->assertSame('2026-02-28', $grid[1]['period_date']);
        $this->assertSame(1000.0, round(array_sum(array_column($grid, 'amount')), 2));
    }

    public function test_prepaid_schedule_posts_due_periods_once_and_completes(): void
    {
        [$company, $owner] = $this->setUpUser();
        Carbon::setTestNow('2026-02-15');
        $data = $this->payload($company);

        $this->actingAs($owner)->post(route('app.amortization-schedules.store'), $data)->assertSessionHasNoErrors();
        $schedule = AmortizationSchedule::firstOrFail();
        $this->assertCount(3, $schedule->entries);

        $this->artisan('amortization:post-due')->assertSuccessful();
        $this->artisan('amortization:post-due')->assertSuccessful(); // idempotent
        $this->assertSame(2, $schedule->entries()->whereNotNull('posted_at')->count());
        $this->assertSame(666.66, $schedule->fresh()->postedAmount());

        $entry = JournalEntry::where('source_type', 'amortization')->orderBy('id')->first();
        $line = $entry->lines->firstWhere('debit', '>', 0);
        $this->assertSame((int) $data['target_account_id'], $line->account_id);
        $this->assertSame((int) $data['balance_account_id'], $entry->lines->firstWhere('credit', '>', 0)->account_id);

        Carbon::setTestNow('2026-03-02');
        $this->artisan('amortization:post-due')->assertSuccessful();
        $this->assertSame('completed', $schedule->fresh()->status);
        $this->assertSame(1000.0, $schedule->fresh()->postedAmount());
        Carbon::setTestNow();
    }

    public function test_deferred_revenue_debits_the_liability_and_credits_revenue(): void
    {
        [$company, $owner] = $this->setUpUser();
        Carbon::setTestNow('2026-01-10');
        $data = $this->payload($company, [
            'type' => 'deferred_revenue',
            'balance_account_id' => $this->acct($company, 'liability', 'L-1')->id,
            'target_account_id' => $this->acct($company, 'revenue', 'R-1')->id,
        ]);
        $this->actingAs($owner)->post(route('app.amortization-schedules.store'), $data)->assertSessionHasNoErrors();
        $this->artisan('amortization:post-due');

        $entry = JournalEntry::where('source_type', 'amortization')->firstOrFail();
        $this->assertSame((int) $data['balance_account_id'], $entry->lines->firstWhere('debit', '>', 0)->account_id);
        $this->assertSame((int) $data['target_account_id'], $entry->lines->firstWhere('credit', '>', 0)->account_id);
        Carbon::setTestNow();
    }

    public function test_wrong_account_types_are_rejected(): void
    {
        [$company, $owner] = $this->setUpUser();
        $data = $this->payload($company, ['balance_account_id' => $this->acct($company, 'liability', 'L-2')->id]);

        $this->actingAs($owner)->post(route('app.amortization-schedules.store'), $data)->assertSessionHasErrors('balance_account_id');
        $this->assertSame(0, AmortizationSchedule::count());
    }

    public function test_cancel_removes_unposted_periods_but_keeps_posted_ones(): void
    {
        [$company, $owner] = $this->setUpUser();
        Carbon::setTestNow('2026-01-05');
        $this->actingAs($owner)->post(route('app.amortization-schedules.store'), $this->payload($company));
        $schedule = AmortizationSchedule::firstOrFail();
        $this->actingAs($owner)->post(route('app.amortization-schedules.post-due', $schedule))->assertSessionHas('status');
        $this->actingAs($owner)->post(route('app.amortization-schedules.cancel', $schedule));

        $this->assertSame('cancelled', $schedule->fresh()->status);
        $this->assertSame(1, $schedule->entries()->count());
        $this->artisan('amortization:post-due');
        $this->assertSame(1, JournalEntry::where('source_type', 'amortization')->count());
        Carbon::setTestNow();
    }

    public function test_locked_period_leaves_the_amortization_unposted_for_retry(): void
    {
        [$company, $owner] = $this->setUpUser();
        Carbon::setTestNow('2026-01-05');
        $this->actingAs($owner)->post(route('app.amortization-schedules.store'), $this->payload($company));
        $company->update(['accounting_lock_date' => '2026-01-31']);

        $this->artisan('amortization:post-due')->assertSuccessful();
        $this->assertSame(0, JournalEntry::where('source_type', 'amortization')->count());
        $this->assertSame(0, AmortizationSchedule::first()->entries()->whereNotNull('posted_at')->count());
        Carbon::setTestNow();
    }

    private function accrual(User $owner, Company $c, array $extra = [])
    {
        $exp = $this->acct($c, 'expense', 'X-'.uniqid());
        $liab = $this->acct($c, 'liability', 'Y-'.uniqid());

        return $this->actingAs($owner)->post(route('app.journals.manual.store'), $extra + [
            'entry_date' => '2026-01-31', 'description' => 'Accrue rent',
            'lines' => [
                ['account_id' => $exp->id, 'debit' => 500, 'credit' => null],
                ['account_id' => $liab->id, 'debit' => null, 'credit' => 500],
            ],
        ]);
    }

    public function test_auto_reversal_posts_a_mirror_on_the_date_and_only_once(): void
    {
        [$company, $owner] = $this->setUpUser();
        $this->accrual($owner, $company, ['auto_reverse_on' => '2026-02-01'])->assertSessionHasNoErrors();
        $entry = JournalEntry::where('source_type', 'manual')->firstOrFail();
        $this->assertSame('2026-02-01', $entry->auto_reverse_on->toDateString());

        Carbon::setTestNow('2026-01-31');
        $this->artisan('journals:post-auto-reversals');
        $this->assertSame(0, JournalEntry::where('source_type', 'manual_reversal')->count());

        Carbon::setTestNow('2026-02-01');
        $this->artisan('journals:post-auto-reversals');
        $this->artisan('journals:post-auto-reversals');

        $reversal = JournalEntry::where('source_type', 'manual_reversal')->firstOrFail();
        $this->assertSame('2026-02-01', $reversal->entry_date->toDateString());
        $this->assertSame(500.0, $reversal->totalDebit());
        $this->assertNotNull($entry->fresh()->auto_reversed_at);
        $this->assertSame(1, JournalEntry::where('source_type', 'manual_reversal')->count());
        Carbon::setTestNow();
    }

    public function test_an_entry_reversed_by_hand_is_not_reversed_again(): void
    {
        [$company, $owner] = $this->setUpUser();
        $this->accrual($owner, $company, ['auto_reverse_on' => '2026-02-01']);
        $entry = JournalEntry::where('source_type', 'manual')->firstOrFail();
        $this->actingAs($owner)->post(route('app.journals.reverse', $entry), []);

        Carbon::setTestNow('2026-02-05');
        $this->artisan('journals:post-auto-reversals');
        $this->assertSame(1, JournalEntry::where('source_type', 'manual_reversal')->count());
        $this->assertNotNull($entry->fresh()->auto_reversed_at);
        Carbon::setTestNow();
    }

    public function test_auto_reverse_date_must_be_after_the_entry_date(): void
    {
        [$company, $owner] = $this->setUpUser();
        $this->accrual($owner, $company, ['auto_reverse_on' => '2026-01-31'])->assertSessionHasErrors('auto_reverse_on');
        $this->assertSame(0, JournalEntry::where('source_type', 'manual')->count());
    }

    public function test_pending_approval_carries_the_auto_reverse_date_to_the_posted_entry(): void
    {
        [$company, $owner] = $this->setUpUser();
        $company->update(['manual_journal_approval_threshold' => 100]);
        $this->accrual($owner, $company, ['auto_reverse_on' => '2026-02-01']);

        $pending = \App\Models\PendingManualJournalEntry::firstOrFail();
        $this->assertSame('2026-02-01', $pending->auto_reverse_on->toDateString());

        $approver = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($approver)->post(route('app.journals.pending.approve', $pending))->assertSessionHasNoErrors();
        $this->assertSame('2026-02-01', JournalEntry::where('source_type', 'manual')->firstOrFail()->auto_reverse_on->toDateString());
    }

    public function test_new_pages_render(): void
    {
        [, $owner] = $this->setUpUser();
        $this->actingAs($owner)->get(route('app.amortization-schedules.index'))->assertOk();
        $this->actingAs($owner)->get(route('app.amortization-schedules.create'))->assertOk();
        $this->actingAs($owner)->get(route('app.journals.manual.create'))->assertOk()->assertSee('Auto-reverse on');
    }
}
