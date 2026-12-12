<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bulk recoding (Accounting Module Audit, "Do next" tier) — change the
 * GL account and/or category on several expenses at once. Reuses the
 * same delete-posting-then-repost mechanism update() already applies to
 * a single already-approved expense (see ExpenseEditDeleteAuditTest),
 * looped per selected row.
 */
class ExpenseBulkRecodeTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Recode Co.', 'slug' => 'recode-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function expense(User $owner, array $overrides = []): Expense
    {
        return Expense::create(array_merge([
            'company_id' => $owner->company_id, 'gross_amount' => 115, 'amount' => 100, 'vat_amount' => 15,
            'tax_category' => 'standard_15', 'expense_date' => now()->toDateString(), 'status' => 'approved',
        ], $overrides));
    }

    private function newAccountId(int $companyId): int
    {
        return Account::where('company_id', $companyId)->where('code', '5100')->first()->id;
    }

    public function test_recoding_a_pending_expense_just_updates_it_with_no_ledger_activity(): void
    {
        $owner = $this->makeOwner();
        $expense = $this->expense($owner, ['status' => 'pending_approval']);
        $newAccountId = $this->newAccountId($owner->company_id);

        $this->actingAs($owner)->post(route('app.expenses.bulk-recode'), [
            'ids' => [$expense->id],
            'account_id' => $newAccountId,
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame($newAccountId, $expense->fresh()->account_id);
        $this->assertSame(0, JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->count());
    }

    public function test_recoding_an_approved_expense_reverses_and_reposts_the_ledger_under_the_new_account(): void
    {
        $owner = $this->makeOwner();
        $expense = $this->expense($owner);
        app(\App\Services\Accounting\LedgerPostingService::class)->postExpense($expense);
        $newAccountId = $this->newAccountId($owner->company_id);

        $this->actingAs($owner)->post(route('app.expenses.bulk-recode'), [
            'ids' => [$expense->id],
            'account_id' => $newAccountId,
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame($newAccountId, $expense->fresh()->account_id);
        $this->assertSame(1, JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->count());
        $entry = JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->first();
        $this->assertTrue($entry->lines()->where('account_id', $newAccountId)->exists());

        $log = AuditLog::where('action', 'expense.bulk_recode')->where('subject_id', $expense->id)->first();
        $this->assertNotNull($log);
    }

    public function test_recoding_the_category_leaves_the_account_untouched(): void
    {
        $owner = $this->makeOwner();
        $category = ExpenseCategory::create(['company_id' => $owner->company_id, 'name' => 'Travel']);
        $expense = $this->expense($owner, ['status' => 'pending_approval']);

        $this->actingAs($owner)->post(route('app.expenses.bulk-recode'), [
            'ids' => [$expense->id],
            'expense_category_id' => $category->id,
        ])->assertSessionDoesntHaveErrors();

        $expense->refresh();
        $this->assertSame($category->id, $expense->expense_category_id);
        $this->assertNull($expense->account_id);
    }

    public function test_multiple_expenses_are_recoded_in_one_request(): void
    {
        $owner = $this->makeOwner();
        $a = $this->expense($owner, ['status' => 'pending_approval']);
        $b = $this->expense($owner, ['status' => 'pending_approval']);
        $newAccountId = $this->newAccountId($owner->company_id);

        $this->actingAs($owner)->post(route('app.expenses.bulk-recode'), [
            'ids' => [$a->id, $b->id],
            'account_id' => $newAccountId,
        ])->assertSessionHas('status');

        $this->assertSame($newAccountId, $a->fresh()->account_id);
        $this->assertSame($newAccountId, $b->fresh()->account_id);
    }

    public function test_a_rejected_expense_is_skipped_and_left_untouched(): void
    {
        $owner = $this->makeOwner();
        $expense = $this->expense($owner, ['status' => 'rejected']);
        $newAccountId = $this->newAccountId($owner->company_id);

        $this->actingAs($owner)->post(route('app.expenses.bulk-recode'), [
            'ids' => [$expense->id],
            'account_id' => $newAccountId,
        ])->assertSessionDoesntHaveErrors();

        $this->assertNull($expense->fresh()->account_id);
    }

    public function test_a_backfilled_expense_mirroring_a_manual_journal_entry_is_never_touched(): void
    {
        $owner = $this->makeOwner();
        $manualEntry = JournalEntry::create([
            'company_id' => $owner->company_id, 'entry_number' => 'JE-00001', 'entry_date' => now()->toDateString(),
            'source_type' => 'manual', 'description' => 'Backfill',
        ]);
        $expense = $this->expense($owner, ['linked_journal_entry_id' => $manualEntry->id]);
        $newAccountId = $this->newAccountId($owner->company_id);

        $this->actingAs($owner)->post(route('app.expenses.bulk-recode'), [
            'ids' => [$expense->id],
            'account_id' => $newAccountId,
        ])->assertSessionDoesntHaveErrors();

        $this->assertNull($expense->fresh()->account_id);
        $this->assertSame(0, JournalEntry::where('source_type', 'expense')->where('source_id', $expense->id)->count());
    }

    public function test_another_companys_expense_is_never_touched(): void
    {
        $owner = $this->makeOwner();
        $otherOwner = $this->makeOwner();
        $foreignExpense = $this->expense($otherOwner, ['status' => 'pending_approval']);
        $newAccountId = $this->newAccountId($owner->company_id);

        $this->actingAs($owner)->post(route('app.expenses.bulk-recode'), [
            'ids' => [$foreignExpense->id],
            'account_id' => $newAccountId,
        ])->assertSessionDoesntHaveErrors();

        $this->assertNull($foreignExpense->fresh()->account_id);
    }

    public function test_choosing_neither_a_new_account_nor_category_is_rejected(): void
    {
        $owner = $this->makeOwner();
        $expense = $this->expense($owner, ['status' => 'pending_approval']);

        $this->actingAs($owner)->post(route('app.expenses.bulk-recode'), [
            'ids' => [$expense->id],
        ])->assertSessionHasErrors('recode');
    }

    public function test_staff_lock_date_blocks_recoding_a_posted_expense_in_the_locked_period_but_skips_rather_than_aborts(): void
    {
        $owner = $this->makeOwner();
        $owner->company->update(['staff_lock_date' => now()->toDateString()]);
        $role = \App\Models\Role::create(['company_id' => $owner->company_id, 'name' => 'Bookkeeper', 'slug' => 'bookkeeper', 'permissions' => ['accounting', 'expenses']]);
        $staffUser = User::factory()->create(['role' => 'member', 'company_id' => $owner->company_id, 'status' => 'active']);
        $staffUser->roles()->attach($role);

        $locked = $this->expense($owner, ['expense_date' => now()->subDays(2)->toDateString()]);
        $this->actingAs($owner);
        app(\App\Services\Accounting\LedgerPostingService::class)->postExpense($locked);
        $unlocked = $this->expense($owner, ['status' => 'pending_approval']);
        $newAccountId = $this->newAccountId($owner->company_id);

        $this->actingAs($staffUser)->post(route('app.expenses.bulk-recode'), [
            'ids' => [$locked->id, $unlocked->id],
            'account_id' => $newAccountId,
        ])->assertSessionDoesntHaveErrors();

        $this->assertNull($locked->fresh()->account_id);
        $this->assertSame($newAccountId, $unlocked->fresh()->account_id);
    }
}
