<?php

namespace Tests\Feature;

use App\Exceptions\AccountRetirementException;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountMerge;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\AccountRetirementService;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Account Merge & Retirement. The motivating case: a supplier has two
 * accounts — 2010 (balance 0.00, several posted entries) and a sub-account
 * of 2000 holding 237.33 Cr — and they need to end as one live account with
 * the other retired, with no history edited or deleted.
 */
class AccountMergeAndRetirementTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private function setUpCompany(): void
    {
        $this->company = Company::create(['name' => 'AMR Co.', 'slug' => 'amr-'.uniqid(), 'currency' => 'SAR']);
        Account::seedSystemAccounts($this->company->id);
        AccountMapping::seedDefaults($this->company->id);
        $this->owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
        $this->actingAs($this->owner);
    }

    private function acct(string $code, string $name = null, string $type = 'liability', string $nb = 'credit'): Account
    {
        return Account::create(['company_id' => $this->company->id, 'code' => $code, 'name' => $name ?? "Acct $code", 'type' => $type, 'normal_balance' => $nb]);
    }

    private function postTo(Account $account, float $amount, string $side = 'credit', string $desc = 'entry'): void
    {
        $cash = Account::where('company_id', $this->company->id)->where('code', '1000')->first();
        $lines = $side === 'credit'
            ? [['account_id' => $cash->id, 'debit' => $amount, 'credit' => 0], ['account_id' => $account->id, 'debit' => 0, 'credit' => $amount]]
            : [['account_id' => $account->id, 'debit' => $amount, 'credit' => 0], ['account_id' => $cash->id, 'debit' => 0, 'credit' => $amount]];
        app(LedgerPostingService::class)->postManual($this->company, $desc, now()->subDays(5), $lines);
    }

    private function net(Account $account): float
    {
        return round((float) \DB::table('journal_entry_lines')->where('account_id', $account->id)->selectRaw('SUM(debit)-SUM(credit) as n')->value('n'), 2);
    }

    private function service(): AccountRetirementService
    {
        return app(AccountRetirementService::class);
    }

    /** The real-world example: 2010 nets to zero over 8 entries, 2000-004 holds 237.33 Cr. */
    private function duplicatePair(): array
    {
        $a = $this->acct('2010', 'SHAERIKAIH ALGAZAIERIH');
        $b = $this->acct('2000-004', 'SHAERIKAIH ALGAZAIERIH ALERIBAIH');
        for ($i = 0; $i < 4; $i++) {
            $this->postTo($a, 100, 'credit');
            $this->postTo($a, 100, 'debit');
        }
        $this->postTo($b, 300, 'credit');
        $this->postTo($b, 62.67, 'debit');

        return [$a, $b];
    }

    public function test_merge_moves_the_net_balance_with_one_journal_and_retires_the_source(): void
    {
        $this->setUpCompany();
        [$a, $b] = $this->duplicatePair();
        $this->assertSame(0.0, $this->net($a));
        $this->assertSame(-237.33, $this->net($b));
        $historyBefore = \DB::table('journal_entry_lines')->whereIn('account_id', [$a->id, $b->id])->count();

        $merge = $this->service()->merge($this->company, [$b->id], $a->id, 'Duplicate supplier account');

        $this->assertSame(-237.33, $this->net($a), 'the target now carries the balance');
        $this->assertSame(0.0, $this->net($b->fresh()), 'the source nets to zero');
        $this->assertSame($historyBefore + 2, \DB::table('journal_entry_lines')->whereIn('account_id', [$a->id, $b->id])->count(), 'only the two reclass lines were added; nothing edited or removed');

        $entry = $merge->journalEntry()->with('lines')->first();
        $this->assertSame('account_merge', $entry->source_type);
        $this->assertSame($entry->totalDebit(), (float) $entry->lines->sum('credit'));

        $b = $b->fresh();
        $this->assertSame('merged', $b->status);
        $this->assertFalse($b->is_postable);
        $this->assertFalse($b->is_visible_in_pickers);
        $this->assertFalse($b->is_active);
        $this->assertSame($a->id, $b->merged_into_account_id);
        $this->assertSame(AccountMerge::OP_MERGE, $merge->operation);
        $this->assertSame(1, AccountMerge::count());
    }

    public function test_retired_and_merged_accounts_stay_in_reports_but_leave_the_pickers(): void
    {
        $this->setUpCompany();
        [$a, $b] = $this->duplicatePair();
        $this->service()->merge($this->company, [$b->id], $a->id, 'dup');

        $this->assertTrue(Account::inReports()->where('id', $b->id)->exists());
        $this->assertFalse(Account::where('is_active', true)->where('id', $b->id)->exists());

        $this->get(route('app.journals.manual.create'))->assertDontSee('2000-004 — ');
        $this->get(route('app.accounts.index', ['show_inactive' => 1]))->assertSee('Merged into 2010');
    }

    public function test_plain_retire_works_for_a_zero_balance_account_with_postings_and_is_blocked_otherwise(): void
    {
        $this->setUpCompany();
        [$a, $b] = $this->duplicatePair();

        $this->postTo($a, 50, 'credit');
        $this->postTo($a, 50, 'debit');
        $this->assertTrue($a->journalEntryLines()->exists());

        $this->service()->retire($this->company, [$a->id], 'No longer used');
        $this->assertSame('retired', $a->fresh()->status);
        $this->assertFalse($a->fresh()->is_postable);

        $this->expectException(AccountRetirementException::class);
        $this->service()->retire($this->company, [$b->id], 'has a balance');
    }

    public function test_a_retired_account_can_be_reactivated_but_a_merged_one_cannot(): void
    {
        $this->setUpCompany();
        [$a, $b] = $this->duplicatePair();
        $this->service()->retire($this->company, [$a->id], 'tidy up');
        $this->service()->reactivate($a->fresh());
        $this->assertSame('active', $a->fresh()->status);
        $this->assertTrue($a->fresh()->is_active);

        $this->service()->merge($this->company, [$b->id], $a->id, 'dup');
        $this->expectException(AccountRetirementException::class);
        $this->service()->reactivate($b->fresh());
    }

    public function test_nothing_can_post_to_a_retired_account_and_stale_references_follow_the_merge(): void
    {
        $this->setUpCompany();
        [$a, $b] = $this->duplicatePair();
        $this->service()->merge($this->company, [$b->id], $a->id, 'dup');

        $cash = Account::where('company_id', $this->company->id)->where('code', '1000')->first();
        // A stale reference to the merged account lands on the target instead.
        $entry = app(LedgerPostingService::class)->postManual($this->company, 'late bill', now(), [
            ['account_id' => $cash->id, 'debit' => 10, 'credit' => 0], ['account_id' => $b->id, 'debit' => 0, 'credit' => 10],
        ]);
        $this->assertEqualsCanonicalizing([$cash->id, $a->id], $entry->lines->pluck('account_id')->all());

        // A plainly retired account is refused outright.
        $c = $this->acct('2020');
        $this->service()->retire($this->company, [$c->id], 'unused');
        $this->expectException(\InvalidArgumentException::class);
        app(LedgerPostingService::class)->postManual($this->company, 'nope', now(), [
            ['account_id' => $cash->id, 'debit' => 5, 'credit' => 0], ['account_id' => $c->id, 'debit' => 0, 'credit' => 5],
        ]);
    }

    public function test_configuration_pointing_at_the_source_follows_the_target(): void
    {
        $this->setUpCompany();
        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'S1', 'type' => 'company']);
        $supplierAccount = $supplier->glAccount();
        $target = $this->acct('2010', 'Kept', 'liability', 'credit');
        $this->postTo($supplierAccount, 40, 'credit');

        $this->service()->merge($this->company, [$supplierAccount->id], $target->id, 'one account per supplier');

        $this->assertSame($target->id, $supplier->fresh()->account_id);
        $this->assertSame($target->id, $supplier->fresh()->glAccount()->id, 'future postings go to the target');
        $this->assertSame(-40.0, $this->net($target));
    }

    public function test_children_move_up_and_system_or_mismatched_accounts_are_refused(): void
    {
        $this->setUpCompany();
        $keep = $this->acct('2010');
        $old = $this->acct('2011');
        $child = Account::create(['company_id' => $this->company->id, 'code' => '2011-1', 'name' => 'child', 'type' => 'liability', 'normal_balance' => 'credit', 'parent_account_id' => $old->id]);
        $this->service()->merge($this->company, [$old->id], $keep->id, 'dup');
        $this->assertSame($keep->id, $child->fresh()->parent_account_id);

        $system = Account::where('company_id', $this->company->id)->where('code', '2000')->first();
        $other = $this->acct('2030');
        $preview = $this->service()->previewMerge($this->company, [$system->id], $other->id);
        $this->assertNotEmpty($preview['blockers']);

        $asset = $this->acct('1900', 'Some asset', 'asset', 'debit');
        $preview = $this->service()->previewMerge($this->company, [$asset->id], $other->id);
        $this->assertStringContainsString('same account type', implode(' ', $preview['blockers']));
    }

    public function test_a_locked_period_blocks_a_merge_that_has_to_post_a_journal(): void
    {
        $this->setUpCompany();
        [$a, $b] = $this->duplicatePair();
        $this->company->update(['accounting_lock_date' => now()->addDay()->toDateString()]);

        $this->expectException(AccountRetirementException::class);
        $this->service()->merge($this->company->fresh(), [$b->id], $a->id, 'dup');
    }

    public function test_reversing_a_merge_restores_everything_by_compensating_journal(): void
    {
        $this->setUpCompany();
        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'S2', 'type' => 'company']);
        $b = $supplier->glAccount();
        $a = $this->acct('2010');
        $this->postTo($b, 237.33, 'credit');

        $merge = $this->service()->merge($this->company, [$b->id], $a->id, 'dup');
        $this->service()->reverseMerge($merge, 'merged the wrong pair');

        $this->assertSame(-237.33, $this->net($b->fresh()), 'balance is back on the original account');
        $this->assertSame(0.0, $this->net($a));
        $this->assertSame('active', $b->fresh()->status);
        $this->assertTrue($b->fresh()->is_active);
        $this->assertSame($b->id, $supplier->fresh()->account_id);
        $merge->refresh();
        $this->assertSame('reversed', $merge->status);
        $this->assertSame('account_merge_reversal', $merge->reversalJournalEntry->source_type);
        $this->assertNotNull($merge->journal_entry_id, 'the merge itself is never deleted');

        $this->expectException(AccountRetirementException::class);
        $this->service()->reverseMerge($merge, 'again');
    }

    public function test_the_screens_preview_merge_and_reverse(): void
    {
        $this->setUpCompany();
        [$a, $b] = $this->duplicatePair();

        $this->get(route('app.accounts.merge.create', ['sources' => [$b->id], 'target' => $a->id, 'reason' => 'dup']))
            ->assertOk()->assertSee('237.33')->assertSee('Confirm merge');

        $this->post(route('app.accounts.merge.store'), ['sources' => [$b->id], 'target' => $a->id, 'reason' => 'dup'])
            ->assertRedirect(route('app.accounts.merges.index'));
        $this->get(route('app.accounts.merges.index'))->assertOk()->assertSee('Completed');

        $merge = AccountMerge::first();
        $this->post(route('app.accounts.merges.reverse', $merge), ['reason' => 'oops'])->assertSessionDoesntHaveErrors();
        $this->assertSame('reversed', $merge->fresh()->status);

        $this->post(route('app.accounts.retire', $a), ['reason' => 'no longer used'])->assertSessionDoesntHaveErrors();
        $this->assertSame('retired', $a->fresh()->status);
    }
}
