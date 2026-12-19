<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\ApprovalChainStep;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillAndTransferApprovalChainTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $company = Company::create(['name' => 'Chain Co', 'slug' => 'ch-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $finance = Role::create(['company_id' => $company->id, 'name' => 'Finance', 'slug' => 'fin-'.uniqid(), 'permissions' => ['purchases', 'cash_banks']]);
        $approver = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $approver->roles()->attach($finance);
        $outsider = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $outsider->roles()->attach(Role::create(['company_id' => $company->id, 'name' => 'Clerk', 'slug' => 'clerk-'.uniqid(), 'permissions' => ['purchases', 'cash_banks']]));

        return [$company, $owner, $finance, $approver, $outsider];
    }

    public function test_a_bill_over_the_tier_waits_for_the_step_role_and_posts_only_after_approval(): void
    {
        [$company, $owner, $finance, $approver, $outsider] = $this->world();
        ApprovalChainStep::create(['company_id' => $company->id, 'document_type' => 'bill', 'step_number' => 1, 'role_id' => $finance->id, 'min_amount' => 1000]);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'S']);
        $bill = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'draft', 'bill_date' => now()->toDateString(), 'currency' => 'SAR', 'subtotal' => 5000, 'vat_total' => 0, 'total' => 5000]);
        BillItem::create(['bill_id' => $bill->id, 'description' => 'x', 'quantity' => 1, 'unit_price' => 5000, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 5000]);

        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertRedirect();
        $this->assertSame('pending_approval', $bill->fresh()->status);
        $this->assertSame(0, JournalEntry::where('source_type', 'bill')->where('source_id', $bill->id)->count());

        $this->actingAs($outsider)->post(route('app.bills.approve', $bill))->assertForbidden();

        $this->actingAs($approver)->post(route('app.bills.approve', $bill))->assertRedirect();
        $this->assertSame('posted', $bill->fresh()->status);
        $this->assertSame(1, JournalEntry::where('source_type', 'bill')->where('source_id', $bill->id)->count());
    }

    public function test_a_bill_below_every_tier_posts_straight_away(): void
    {
        [$company, $owner, $finance] = $this->world();
        ApprovalChainStep::create(['company_id' => $company->id, 'document_type' => 'bill', 'step_number' => 1, 'role_id' => $finance->id, 'min_amount' => 1000]);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'S']);
        $bill = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-2', 'status' => 'draft', 'bill_date' => now()->toDateString(), 'currency' => 'SAR', 'subtotal' => 200, 'vat_total' => 0, 'total' => 200]);
        BillItem::create(['bill_id' => $bill->id, 'description' => 'x', 'quantity' => 1, 'unit_price' => 200, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => 200]);

        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertRedirect();
        $this->assertSame('posted', $bill->fresh()->status);
    }

    public function test_a_transfer_over_the_tier_does_not_move_money_until_approved(): void
    {
        [$company, $owner, $finance, $approver, $outsider] = $this->world();
        ApprovalChainStep::create(['company_id' => $company->id, 'document_type' => 'bank_transfer', 'step_number' => 1, 'role_id' => $finance->id, 'min_amount' => 500]);
        $from = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 10000, 'is_active' => true]);
        $to = BankAccount::create(['company_id' => $company->id, 'name' => 'Second', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);

        $this->actingAs($outsider)->post(route('app.bank-transfers.store'), [
            'from_bank_account_id' => $from->id, 'to_bank_account_id' => $to->id, 'amount' => 2000, 'date' => '2026-03-01',
        ])->assertRedirect();

        $transfer = BankTransfer::firstOrFail();
        $this->assertSame('pending_approval', $transfer->status);
        $this->assertSame(0, JournalEntry::where('source_type', 'bank_transfer')->count());
        $this->assertEqualsWithDelta(10000, $from->fresh()->currentBalance(), 0.005);

        $this->actingAs($outsider)->post(route('app.bank-transfers.approve', $transfer))->assertForbidden();
        $this->actingAs($outsider)->put(route('app.bank-transfers.update', $transfer), [
            'from_bank_account_id' => $from->id, 'to_bank_account_id' => $to->id, 'amount' => 1, 'date' => '2026-03-01',
        ]);
        $this->assertEquals(2000, $transfer->fresh()->amount, 'a pending transfer cannot be edited');

        $this->actingAs($approver)->post(route('app.bank-transfers.approve', $transfer))->assertRedirect();

        $this->assertSame('issued', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(8000, $from->fresh()->currentBalance(), 0.005);
        $this->assertEqualsWithDelta(2000, $to->fresh()->currentBalance(), 0.005);
    }

    public function test_a_rejected_transfer_never_posts_and_can_be_deleted(): void
    {
        [$company, $owner, $finance, $approver, $outsider] = $this->world();
        ApprovalChainStep::create(['company_id' => $company->id, 'document_type' => 'bank_transfer', 'step_number' => 1, 'role_id' => $finance->id, 'min_amount' => 0]);
        $from = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 10000, 'is_active' => true]);
        $to = BankAccount::create(['company_id' => $company->id, 'name' => 'Second', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);

        $this->actingAs($outsider)->post(route('app.bank-transfers.store'), ['from_bank_account_id' => $from->id, 'to_bank_account_id' => $to->id, 'amount' => 300, 'date' => '2026-03-01']);
        $transfer = BankTransfer::firstOrFail();

        $this->actingAs($approver)->post(route('app.bank-transfers.reject', $transfer), ['rejection_reason' => 'not budgeted'])->assertRedirect();
        $this->assertSame('rejected', $transfer->fresh()->status);
        $this->assertSame(0, JournalEntry::where('source_type', 'bank_transfer')->count());

        // The backfill must never post a rejected (or pending) transfer.
        $this->artisan('bank:post-missing-transfers', ['--apply' => true])->assertSuccessful();
        $this->assertSame(0, JournalEntry::where('source_type', 'bank_transfer')->count());

        $this->actingAs($outsider)->delete(route('app.bank-transfers.destroy', $transfer))->assertRedirect();
        $this->assertSoftDeleted($transfer);
    }

    public function test_the_backfill_skips_voided_and_deleted_transfers(): void
    {
        [$company] = $this->world();
        $from = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 1000, 'is_active' => true]);
        $to = BankAccount::create(['company_id' => $company->id, 'name' => 'Second', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);
        $base = ['company_id' => $company->id, 'from_bank_account_id' => $from->id, 'to_bank_account_id' => $to->id, 'amount' => 100, 'date' => '2026-01-01'];
        BankTransfer::create($base + ['status' => 'void']);
        $deleted = BankTransfer::create($base + ['status' => 'issued']);
        $deleted->delete();

        $this->artisan('bank:post-missing-transfers', ['--apply' => true])->assertSuccessful();

        $this->assertSame(0, JournalEntry::where('source_type', 'bank_transfer')->count());
    }
}
