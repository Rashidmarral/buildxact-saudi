<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\BillPaymentAllocation;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Create a bill_payment_allocations table. Add a 'Link Existing
 * Payment' button on the Bill page. This must allow selecting
 * unallocated Payment Vouchers and linking them to the Bill without
 * duplicating General Ledger entries."
 */
class BillPaymentAllocationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeBill(Company $company, Supplier $supplier, float $total = 1150): Bill
    {
        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-'.uniqid(),
            'bill_date' => now(), 'status' => 'posted', 'currency' => 'SAR',
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total,
        ]);
        app(LedgerPostingService::class)->postBillPosted($bill);

        return $bill;
    }

    private function makeUnallocatedVoucher(Company $company, BankAccount $bank, Supplier $supplier, float $amount): PaymentVoucher
    {
        $voucher = PaymentVoucher::create([
            'company_id' => $company->id, 'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id,
            'voucher_number' => 'PV-'.uniqid(), 'date' => now(), 'payee_name' => $supplier->name,
            'amount' => $amount, 'method' => 'bank_transfer', 'status' => 'issued',
        ]);
        app(LedgerPostingService::class)->postPaymentVoucher($voucher);

        return $voucher;
    }

    public function test_linking_a_payment_voucher_settles_the_bill_without_a_new_journal_entry(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 1150);

        $journalCountBefore = JournalEntry::where('company_id', $company->id)->count();

        $response = $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), [
            'payment_voucher_id' => [$voucher->id],
        ]);

        $response->assertSessionDoesntHaveErrors();
        $this->assertSame($journalCountBefore, JournalEntry::where('company_id', $company->id)->count(), 'Linking must never post a new journal entry.');
        $this->assertSame(0, JournalEntry::where('company_id', $company->id)->where('source_type', 'bill_payment')->count());

        $bill->refresh();
        $this->assertSame(1150.0, (float) $bill->amount_paid);
        $this->assertSame(0.0, $bill->balanceDue());
        $this->assertTrue($bill->isFullyPaid());

        $allocation = BillPaymentAllocation::where('bill_id', $bill->id)->first();
        $this->assertNotNull($allocation);
        $this->assertSame($voucher->id, $allocation->payment_voucher_id);
        $this->assertSame(1150.0, (float) $allocation->amount);
        $this->assertNotNull($allocation->bill_payment_id);
    }

    public function test_a_linked_voucher_no_longer_appears_as_linkable(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier, 2300);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 1150);

        $this->actingAs($owner)->get(route('app.bills.show', $bill))
            ->assertOk()->assertSee(__('Link Existing Payment'));

        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), ['payment_voucher_id' => [$voucher->id]])
            ->assertSessionDoesntHaveErrors();

        // Another bill for the same supplier must not offer the
        // now-linked voucher any more.
        $otherBill = $this->makeBill($company, $supplier, 500);
        $this->actingAs($owner)->get(route('app.bills.show', $otherBill))
            ->assertOk()->assertDontSee($voucher->voucher_number);
    }

    public function test_linking_payments_that_exceed_the_balance_due_is_rejected(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier, 1000);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 1150);

        $response = $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), [
            'payment_voucher_id' => [$voucher->id],
        ]);

        $response->assertSessionHasErrors('payment_voucher_id');
        $this->assertSame(0.0, (float) $bill->fresh()->amount_paid);
        $this->assertSame(0, BillPaymentAllocation::where('bill_id', $bill->id)->count());
    }

    public function test_a_voucher_already_linked_elsewhere_is_skipped_not_double_linked(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier, 1150);
        $otherBill = $this->makeBill($company, $supplier, 1150);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 1150);

        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), ['payment_voucher_id' => [$voucher->id]])
            ->assertSessionDoesntHaveErrors();

        $response = $this->actingAs($owner)->post(route('app.bills.link-payment', $otherBill), [
            'payment_voucher_id' => [$voucher->id],
        ]);

        $response->assertSessionHasErrors('payment_voucher_id');
        $this->assertSame(1, BillPaymentAllocation::where('payment_voucher_id', $voucher->id)->count());
        $this->assertSame(0.0, (float) $otherBill->fresh()->amount_paid);
    }

    public function test_the_link_button_is_hidden_once_the_bill_is_fully_paid(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier, 1150);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 1150);

        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), ['payment_voucher_id' => [$voucher->id]]);

        $this->actingAs($owner)->get(route('app.bills.show', $bill->fresh()))
            ->assertOk()->assertDontSee(__('Link Existing Payment'));
    }
}
