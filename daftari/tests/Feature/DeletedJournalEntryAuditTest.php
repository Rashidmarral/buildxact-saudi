<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * External accounts review finding (EX-16/EX-17): a GL export showed a
 * gap in the journal entry-number sequence with no way to explain it —
 * LedgerPostingService::deletePosting() (the one choke point every
 * edit-then-repost, void and reversal routes through) hard-deleted the
 * entry and its lines with zero trace. Fixed by logging every deletion
 * there to the same Activity Log every other delete already reports to,
 * so a future GL review can filter 'journal_entry.delete' and see
 * exactly what every missing entry number used to contain.
 */
class DeletedJournalEntryAuditTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Delete Audit Co.', 'slug' => 'deleteaudit-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_reposting_an_approved_expense_logs_what_the_deleted_entry_contained(): void
    {
        $owner = $this->makeOwner();
        $expense = Expense::create([
            'company_id' => $owner->company_id, 'gross_amount' => 115, 'amount' => 100, 'vat_amount' => 15,
            'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(), 'status' => 'approved',
        ]);
        app(\App\Services\Accounting\LedgerPostingService::class)->postExpense($expense);
        $entryNumber = \App\Models\JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->first()->entry_number;

        $this->actingAs($owner)->put(route('app.expenses.update', $expense), [
            'gross_amount' => 230, 'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(),
        ])->assertSessionDoesntHaveErrors();

        $log = AuditLog::where('action', 'journal_entry.delete')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($entryNumber, $log->old_value['entry_number']);
        $this->assertSame('expense', $log->old_value['source_type']);
        $this->assertNotEmpty($log->old_value['lines']);
        $this->assertSame(115.0, (float) collect($log->old_value['lines'])->sum('debit'));
        $this->assertStringContainsString($entryNumber, $log->description);
    }

    public function test_deleting_a_posting_directly_logs_its_entry_number_and_lines(): void
    {
        $owner = $this->makeOwner();
        $expense = Expense::create([
            'company_id' => $owner->company_id, 'gross_amount' => 50, 'amount' => 43.48, 'vat_amount' => 6.52,
            'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(), 'status' => 'approved',
        ]);
        $ledger = app(\App\Services\Accounting\LedgerPostingService::class);
        $this->actingAs($owner);
        $entry = $ledger->postExpense($expense);

        $ledger->deletePosting($owner->company, 'expense', $expense->id);

        $log = AuditLog::where('action', 'journal_entry.delete')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($entry->entry_number, $log->old_value['entry_number']);
        $this->assertNotEmpty($log->old_value['lines']);
        $this->assertSame(50.0, (float) collect($log->old_value['lines'])->sum('debit'));
    }
}
