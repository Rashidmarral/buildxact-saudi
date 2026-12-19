<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two quick internal-audit findings fixed together:
 * - A reversal can now carry an optional reason, captured into both the
 *   reversing entry's description and the audit log.
 * - A journal entry line with BOTH a debit and a credit set is rejected
 *   server-side (defense in depth — the JS form only exposes one field).
 */
class ManualJournalEntryUxImprovementsTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'JE UX Co.', 'slug' => 'jeux-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_a_reversal_reason_is_captured_in_the_reversing_entry_and_the_audit_log(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();

        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => now()->toDateString(), 'description' => 'To be reversed',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 250, 'credit' => 0],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 250],
            ],
        ]);
        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->first();

        $this->actingAs($owner)->post(route('app.journals.reverse', $entry), [
            'reason' => 'Miscoded to the wrong account',
        ])->assertSessionDoesntHaveErrors();

        $reversal = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual_reversal')->first();
        $this->assertStringContainsString('Miscoded to the wrong account', $reversal->description);

        $log = AuditLog::where('action', 'journal_entry.reverse')->first();
        $this->assertStringContainsString('Miscoded to the wrong account', $log->description);
    }

    public function test_a_reversal_still_works_with_no_reason_given(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();

        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => now()->toDateString(), 'description' => 'To be reversed',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 250, 'credit' => 0],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 250],
            ],
        ]);
        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->first();

        $this->actingAs($owner)->post(route('app.journals.reverse', $entry))
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect();

        $this->assertNotNull(JournalEntry::where('company_id', $company->id)->where('source_type', 'manual_reversal')->first());
    }

    public function test_a_manual_journal_entry_line_with_both_debit_and_credit_is_rejected(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();

        $response = $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => now()->toDateString(), 'description' => 'Bad line',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 100, 'credit' => 100],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 100],
            ],
        ]);

        $response->assertSessionHasErrors('lines');
        $this->assertNull(JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->first());
    }

    public function test_a_recurring_journal_entry_line_with_both_debit_and_credit_is_rejected(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();

        $response = $this->actingAs($owner)->post(route('app.recurring-journal-entries.store'), [
            'title' => 'Monthly rent', 'frequency' => 'monthly', 'start_date' => now()->toDateString(),
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 100, 'credit' => 100],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 100],
            ],
        ]);

        $response->assertSessionHasErrors('lines');
    }
}
