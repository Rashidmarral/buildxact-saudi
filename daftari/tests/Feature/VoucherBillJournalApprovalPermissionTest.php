<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Company;
use App\Models\PaymentVoucher;
use App\Models\PendingManualJournalEntry;
use App\Models\ReceiptVoucher;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * approvePending()/rejectPending() on Payment Vouchers, Receipt Vouchers,
 * Bills, and Manual Journal Entries never checked the "approvals"
 * permission — unlike ExpenseController::approve()/QuotationController::
 * approveIssuance()/PurchaseOrderController::approve(), which already do.
 * Any user with ordinary module access (cash_banks/purchases/accounting)
 * could approve-and-post a colleague's over-threshold voucher/bill/entry,
 * defeating the whole point of the amount-threshold approval workflow for
 * every document type except Expense/Quotation/PurchaseOrder.
 */
class VoucherBillJournalApprovalPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Approval Permission Co.', 'slug' => 'approval-permission-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeNonApprover(Company $company, array $permissions): User
    {
        $role = Role::create(['company_id' => $company->id, 'name' => 'Staff', 'slug' => 'staff-'.uniqid(), 'permissions' => $permissions]);
        $member = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $member->roles()->attach($role->id);

        return $member;
    }

    private function makeApprover(Company $company, array $permissions): User
    {
        $role = Role::create(['company_id' => $company->id, 'name' => 'Approver', 'slug' => 'approver-'.uniqid(), 'permissions' => array_merge($permissions, ['approvals'])]);
        $member = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $member->roles()->attach($role->id);

        return $member;
    }

    public function test_a_user_without_approvals_permission_cannot_approve_a_pending_payment_voucher(): void
    {
        $company = $this->makeCompany();
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'is_active' => true]);
        $voucher = PaymentVoucher::create([
            'company_id' => $company->id, 'voucher_number' => 'PV-1', 'party_type' => 'manual', 'payee_name' => 'Payee',
            'bank_account_id' => $bankAccount->id, 'date' => now()->toDateString(), 'amount' => 500000,
            'method' => 'cash', 'status' => 'pending_approval',
        ]);
        $staff = $this->makeNonApprover($company, ['cash_banks']);

        $this->actingAs($staff)->post(route('app.payment-vouchers.approve', $voucher))->assertForbidden();
        $this->actingAs($staff)->post(route('app.payment-vouchers.reject', $voucher))->assertForbidden();
        $this->assertSame('pending_approval', $voucher->fresh()->status);

        $approver = $this->makeApprover($company, ['cash_banks']);
        $this->actingAs($approver)->post(route('app.payment-vouchers.approve', $voucher))->assertSessionDoesntHaveErrors();
        $this->assertSame('issued', $voucher->fresh()->status);
    }

    public function test_a_user_without_approvals_permission_cannot_approve_a_pending_receipt_voucher(): void
    {
        $company = $this->makeCompany();
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'is_active' => true]);
        $voucher = ReceiptVoucher::create([
            'company_id' => $company->id, 'voucher_number' => 'RV-1', 'party_type' => 'manual', 'payer_name' => 'Payer',
            'bank_account_id' => $bankAccount->id, 'date' => now()->toDateString(), 'amount' => 500000,
            'method' => 'cash', 'status' => 'pending_approval',
        ]);
        $staff = $this->makeNonApprover($company, ['cash_banks']);

        $this->actingAs($staff)->post(route('app.receipt-vouchers.approve', $voucher))->assertForbidden();
        $this->actingAs($staff)->post(route('app.receipt-vouchers.reject', $voucher))->assertForbidden();
        $this->assertSame('pending_approval', $voucher->fresh()->status);
    }

    public function test_a_user_without_approvals_permission_cannot_approve_a_pending_bill(): void
    {
        $company = $this->makeCompany();
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-1',
            'bill_date' => now(), 'due_date' => now()->addDays(30), 'status' => 'pending_approval', 'currency' => 'SAR',
        ]);
        $staff = $this->makeNonApprover($company, ['purchases']);

        $this->actingAs($staff)->post(route('app.bills.approve', $bill))->assertForbidden();
        $this->actingAs($staff)->post(route('app.bills.reject', $bill))->assertForbidden();
        $this->assertSame('pending_approval', $bill->fresh()->status);
    }

    public function test_a_user_without_approvals_permission_cannot_approve_a_pending_manual_journal_entry(): void
    {
        $company = $this->makeCompany();
        $entry = PendingManualJournalEntry::create([
            'company_id' => $company->id, 'description' => 'Large adjustment', 'entry_date' => now()->toDateString(),
            'status' => 'pending_approval', 'lines' => [], 'total' => 500000,
        ]);
        $staff = $this->makeNonApprover($company, ['accounting']);

        $this->actingAs($staff)->post(route('app.journals.pending.approve', $entry))->assertForbidden();
        $this->actingAs($staff)->post(route('app.journals.pending.reject', $entry))->assertForbidden();
        $this->assertSame('pending_approval', $entry->fresh()->status);
    }
}
