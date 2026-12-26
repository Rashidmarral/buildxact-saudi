<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PendingManualJournalEntry;
use App\Models\RecurringJournalEntry;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * ManualJournalEntryController::store() only posts a manual entry straight
 * away when its total is below Company::manualJournalRequiresApproval()'s
 * threshold — at or above it, the entry is staged as a
 * PendingManualJournalEntry for a second person to approve instead. That
 * check lived only in the controller: RecurringJournalEntry::generateEntry()
 * called LedgerPostingService::postManual() directly with no threshold
 * check at all, so a recurring journal entry at or above the threshold
 * bypassed approval every single time the journals:generate-recurring cron
 * ran it — exactly the control the threshold exists to enforce.
 */
class RecurringJournalEntryApprovalThresholdTest extends TestCase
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

    private function makeRecurring(Company $company, float $amount): RecurringJournalEntry
    {
        $rent = Account::where('company_id', $company->id)->where('type', 'expense')->first();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();

        $recurring = RecurringJournalEntry::create([
            'company_id' => $company->id, 'title' => 'Monthly accrual', 'frequency' => 'monthly',
            'start_date' => now()->subDay()->toDateString(), 'next_run_date' => now()->subDay()->toDateString(),
            'status' => 'active',
        ]);
        $recurring->lines()->createMany([
            ['account_id' => $rent->id, 'debit' => $amount, 'credit' => 0],
            ['account_id' => $cash->id, 'debit' => 0, 'credit' => $amount],
        ]);

        return $recurring;
    }

    public function test_a_recurring_entry_at_or_above_the_threshold_is_staged_not_posted(): void
    {
        $company = $this->makeCompany(['manual_journal_approval_threshold' => 50000]);
        $recurring = $this->makeRecurring($company, 75000);

        Artisan::call('journals:generate-recurring');

        $this->assertDatabaseMissing('journal_entries', ['company_id' => $company->id, 'source_type' => 'manual']);

        $pending = PendingManualJournalEntry::where('company_id', $company->id)->first();
        $this->assertNotNull($pending);
        $this->assertSame('pending_approval', $pending->status);
        $this->assertSame(75000.0, (float) $pending->total);

        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'journal_entry.create_pending')->exists());

        $recurring->refresh();
        $this->assertSame(1, $recurring->generated_count, 'The schedule must still advance even when staged for approval.');
        $this->assertTrue($recurring->next_run_date->gt(now()));
    }

    public function test_a_recurring_entry_below_the_threshold_still_posts_directly(): void
    {
        $company = $this->makeCompany(['manual_journal_approval_threshold' => 50000]);
        $this->makeRecurring($company, 3000);

        Artisan::call('journals:generate-recurring');

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->first();
        $this->assertNotNull($entry);
        $this->assertSame(3000.0, $entry->totalDebit());
        $this->assertSame(0, PendingManualJournalEntry::where('company_id', $company->id)->count());
    }

    public function test_a_null_threshold_leaves_direct_posting_unchanged(): void
    {
        $company = $this->makeCompany(['manual_journal_approval_threshold' => null]);
        $this->makeRecurring($company, 999999);

        Artisan::call('journals:generate-recurring');

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->first();
        $this->assertNotNull($entry);
        $this->assertSame(0, PendingManualJournalEntry::where('company_id', $company->id)->count());
    }

    public function test_approving_the_staged_entry_posts_it_to_the_real_ledger(): void
    {
        $company = $this->makeCompany(['manual_journal_approval_threshold' => 50000]);
        $this->makeRecurring($company, 75000);
        Artisan::call('journals:generate-recurring');

        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $pending = PendingManualJournalEntry::where('company_id', $company->id)->first();

        $this->actingAs($owner)->post(route('app.journals.pending.approve', $pending))->assertSessionDoesntHaveErrors();

        $pending->refresh();
        $this->assertSame('approved', $pending->status);
        $this->assertNotNull($pending->journal_entry_id);
        $this->assertSame(75000.0, JournalEntry::find($pending->journal_entry_id)->totalDebit());
    }
}
