<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExpenseClaimTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Claims Co.', 'slug' => 'claims-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($this->company->id);
        AccountMapping::seedDefaults($this->company->id);
        $this->owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
        $this->staff = User::factory()->create(['role' => 'member', 'company_id' => $this->company->id, 'status' => 'active']);
        $role = Role::create(['company_id' => $this->company->id, 'name' => 'Claimant', 'slug' => 'claimant', 'permissions' => ['expenses']]);
        $this->staff->roles()->attach($role->id);
    }

    private function payload(array $override = []): array
    {
        $category = ExpenseCategory::firstOrCreate(['company_id' => $this->company->id, 'name' => 'Travel']);

        return array_merge([
            'title' => 'Client visit',
            'items' => [
                ['expense_date' => now()->toDateString(), 'description' => 'Taxi', 'vendor_name' => 'Uber', 'expense_category_id' => $category->id, 'gross_amount' => 115, 'tax_category' => 'standard_15'],
                ['expense_date' => now()->toDateString(), 'description' => 'Lunch', 'gross_amount' => 50, 'tax_category' => 'zero_rated'],
            ],
        ], $override);
    }

    public function test_a_staff_member_saves_a_draft_edits_it_and_submits(): void
    {
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->payload())->assertSessionHasNoErrors();
        $claim = ExpenseClaim::firstOrFail();
        $this->assertSame('EXC-00001', $claim->claim_number);
        $this->assertSame('draft', $claim->status);
        $this->assertEquals(165.0, (float) $claim->total);

        $this->get(route('app.expense-claims.edit', $claim))->assertOk()->assertSee('Taxi');
        $this->put(route('app.expense-claims.update', $claim), $this->payload(['title' => 'Edited', 'items' => [
            ['expense_date' => now()->toDateString(), 'description' => 'Taxi', 'gross_amount' => 100, 'tax_category' => 'exempt'],
        ]]))->assertSessionHasNoErrors();
        $this->assertSame('Edited', $claim->fresh()->title);
        $this->assertSame(1, $claim->items()->count());

        $this->post(route('app.expense-claims.submit', $claim))->assertSessionHasNoErrors();
        $this->assertSame('submitted', $claim->fresh()->status);
        // No longer editable once submitted.
        $this->get(route('app.expense-claims.edit', $claim))->assertForbidden();
    }

    public function test_an_empty_or_invalid_claim_is_refused(): void
    {
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), ['title' => 'x', 'items' => []])->assertSessionHasErrors('items');
        $this->post(route('app.expense-claims.store'), $this->payload(['items' => [['expense_date' => 'nope', 'description' => '', 'gross_amount' => -1, 'tax_category' => 'x']]]))->assertSessionHasErrors();
        $this->assertSame(0, ExpenseClaim::count());
    }

    public function test_approving_books_one_owed_expense_per_line_and_notifies_the_claimant(): void
    {
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->payload() + ['action' => 'submit']);
        $claim = ExpenseClaim::firstOrFail();
        $this->assertSame('submitted', $claim->status);

        $entriesBefore = JournalEntry::count();
        $this->actingAs($this->owner)->post(route('app.expense-claims.approve', $claim))->assertSessionHasNoErrors();

        $claim->refresh()->load('items.expense');
        $this->assertSame('approved', $claim->status);
        $this->assertSame($this->owner->id, $claim->approved_by);
        $this->assertCount(2, $claim->items);
        foreach ($claim->items as $item) {
            $this->assertNotNull($item->expense);
            $this->assertTrue($item->expense->paid_by_owner);
            $this->assertNull($item->expense->bank_account_id);
            $this->assertSame($claim->claim_number, $item->expense->reference);
            $this->assertFalse($item->expense->isSettled());
        }
        $taxi = $claim->items->firstWhere('description', 'Taxi')->expense;
        $this->assertEquals(15.0, (float) $taxi->vat_amount);
        $this->assertEquals(100.0, (float) $taxi->amount);
        $this->assertGreaterThan($entriesBefore, JournalEntry::count(), 'approval must post to the ledger');
        $this->assertFalse($claim->isPaid());
        $this->assertSame(1, $this->staff->notifications()->count());
        // Visible to the owner-reimbursement report as money owed back.
        $this->assertSame(2, Expense::where('paid_by_owner', true)->count());

        $this->get(route('app.expense-claims.show', $claim))->assertOk()->assertSee('Pay back')->assertSee('Approved - awaiting payment');

        // Approving twice is refused.
        $this->post(route('app.expense-claims.approve', $claim))->assertSessionHasErrors('claim');
        $this->assertSame(2, Expense::count());
    }

    public function test_you_cannot_approve_your_own_claim_and_non_approvers_cannot_approve(): void
    {
        $this->actingAs($this->owner)->post(route('app.expense-claims.store'), $this->payload() + ['action' => 'submit']);
        $claim = ExpenseClaim::firstOrFail();

        // The owner submitted it, so the owner may not approve it.
        $this->post(route('app.expense-claims.approve', $claim))->assertSessionHasErrors('claim');
        $this->assertSame('submitted', $claim->fresh()->status);

        // A staff member without the approvals permission cannot either.
        $this->actingAs($this->staff)->get(route('app.expense-claims.show', $claim))->assertForbidden();
        $this->post(route('app.expense-claims.approve', $claim))->assertSessionHasErrors('claim');
        $this->assertSame(0, Expense::count());
    }

    public function test_rejecting_needs_a_reason_and_lets_the_claimant_fix_and_resubmit(): void
    {
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->payload() + ['action' => 'submit']);
        $claim = ExpenseClaim::firstOrFail();

        $this->actingAs($this->owner)->post(route('app.expense-claims.reject', $claim), [])->assertSessionHasErrors('rejection_reason');
        $this->post(route('app.expense-claims.reject', $claim), ['rejection_reason' => 'No receipts'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $claim->fresh()->status);
        $this->assertSame(0, Expense::count());

        $this->actingAs($this->staff)->get(route('app.expense-claims.show', $claim))->assertOk()->assertSee('No receipts');
        $this->put(route('app.expense-claims.update', $claim), $this->payload() + ['action' => 'submit'])->assertSessionHasNoErrors();
        $this->assertSame('submitted', $claim->fresh()->status);
        $this->assertNull($claim->fresh()->rejection_reason);
    }

    public function test_claimants_only_see_their_own_claims_while_approvers_see_all(): void
    {
        $this->actingAs($this->owner)->post(route('app.expense-claims.store'), $this->payload(['title' => 'Owner trip']));
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->payload(['title' => 'Staff trip']));

        $this->actingAs($this->staff)->get(route('app.expense-claims.index'))->assertOk()->assertSee('Staff trip')->assertDontSee('Owner trip');
        $this->actingAs($this->owner)->get(route('app.expense-claims.index'))->assertOk()->assertSee('Staff trip')->assertSee('Owner trip');
    }

    public function test_receipts_can_be_attached_and_removed_by_the_claimant(): void
    {
        Storage::fake('public');
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->payload());
        $claim = ExpenseClaim::firstOrFail();

        $this->post(route('app.expense-claims.attachments.store', $claim), ['file' => UploadedFile::fake()->image('receipt.jpg')])->assertSessionHasNoErrors();
        $this->assertSame(1, $claim->attachments()->count());
        $this->get(route('app.expense-claims.show', $claim))->assertSee('receipt.jpg');

        $this->post(route('app.expense-claims.attachments.store', $claim), ['file' => UploadedFile::fake()->create('x.exe', 10)])->assertSessionHasErrors('file');

        $file = $claim->attachments()->first();
        $this->delete(route('app.expense-claims.attachments.destroy', [$claim, $file]))->assertSessionHasNoErrors();
        $this->assertSame(0, $claim->attachments()->count());
    }

    public function test_an_approved_claim_cannot_be_edited_or_deleted(): void
    {
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->payload() + ['action' => 'submit']);
        $claim = ExpenseClaim::firstOrFail();
        $this->actingAs($this->owner)->post(route('app.expense-claims.approve', $claim));

        $this->actingAs($this->staff)->put(route('app.expense-claims.update', $claim), $this->payload())->assertForbidden();
        $this->delete(route('app.expense-claims.destroy', $claim))->assertForbidden();
        $this->assertSame('approved', $claim->fresh()->status);
    }

    public function test_approver_can_deduct_an_advance_already_paid(): void
    {
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->payload(['action' => 'submit']))->assertSessionHasNoErrors();
        $claim = ExpenseClaim::firstOrFail();
        $this->assertSame('submitted', $claim->status);

        $this->actingAs($this->owner)->post(route('app.expense-claims.approve', $claim), ['advance_amount' => 500])
            ->assertSessionHasErrors('claim');
        $this->assertSame('submitted', $claim->fresh()->status);

        $this->actingAs($this->owner)->post(route('app.expense-claims.approve', $claim), ['advance_amount' => 100])
            ->assertSessionHasNoErrors();

        $claim = $claim->fresh();
        $this->assertSame('approved', $claim->status);
        $this->assertEqualsWithDelta(100.0, (float) $claim->advance_amount, 0.001);

        $entry = JournalEntry::where('source_type', 'expense_claim_advance')->where('source_id', $claim->id)->firstOrFail();
        $advances = AccountMapping::resolve($this->company->id, 'EMPLOYEE_ADVANCES');
        $this->assertEqualsWithDelta(100.0, (float) $entry->lines->where('account_id', $advances->id)->sum('credit'), 0.001);
        $this->assertEqualsWithDelta(100.0, (float) $entry->lines->sum('debit'), 0.001);

        $this->actingAs($this->owner)->get(route('app.expense-claims.show', $claim))->assertSee('To pay back');
    }

    public function test_approving_without_an_advance_posts_no_advance_entry(): void
    {
        $this->actingAs($this->staff)->post(route('app.expense-claims.store'), $this->payload(['action' => 'submit']));
        $claim = ExpenseClaim::firstOrFail();

        $this->actingAs($this->owner)->post(route('app.expense-claims.approve', $claim))->assertSessionHasNoErrors();

        $this->assertSame(0, JournalEntry::where('source_type', 'expense_claim_advance')->count());
    }
}
