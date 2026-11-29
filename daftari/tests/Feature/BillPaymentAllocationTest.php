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
 *
 * Professionalized per follow-up feedback: the list is now scoped to
 * the bill's own supplier only (a Transportation Fee voucher from one
 * supplier must never be linkable to an Asphalt Material bill from
 * another), shows each voucher's already-allocated and remaining
 * amounts, and accepts a partial amount per voucher rather than always
 * applying it in full — so a single voucher can be split across more
 * than one bill.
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
            'payments' => [$voucher->id => ['amount' => 1150]],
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

    public function test_a_fully_linked_voucher_no_longer_appears_as_linkable(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier, 2300);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 1150);

        $this->actingAs($owner)->get(route('app.bills.show', $bill))
            ->assertOk()->assertSee(__('Link Existing Payment'));

        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), ['payments' => [$voucher->id => ['amount' => 1150]]])
            ->assertSessionDoesntHaveErrors();

        // Another bill for the same supplier must not offer the
        // now-fully-allocated voucher any more.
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
            'payments' => [$voucher->id => ['amount' => 1150]],
        ]);

        $response->assertSessionHasErrors('payments');
        $this->assertSame(0.0, (float) $bill->fresh()->amount_paid);
        $this->assertSame(0, BillPaymentAllocation::where('bill_id', $bill->id)->count());
    }

    public function test_a_voucher_fully_allocated_elsewhere_is_skipped_not_double_linked(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier, 1150);
        $otherBill = $this->makeBill($company, $supplier, 1150);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 1150);

        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), ['payments' => [$voucher->id => ['amount' => 1150]]])
            ->assertSessionDoesntHaveErrors();

        $response = $this->actingAs($owner)->post(route('app.bills.link-payment', $otherBill), [
            'payments' => [$voucher->id => ['amount' => 1150]],
        ]);

        $response->assertSessionHasErrors('payments');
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

        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), ['payments' => [$voucher->id => ['amount' => 1150]]]);

        $this->actingAs($owner)->get(route('app.bills.show', $bill->fresh()))
            ->assertOk()->assertDontSee(__('Link Existing Payment'));
    }

    /**
     * Critical fix: "a user could accidentally link a 'Transportation
     * Fee' [voucher] to an 'Asphalt Material Bill'" — a voucher paid to
     * a different supplier must never appear as linkable to this bill,
     * even though both are otherwise unallocated and issued.
     */
    public function test_a_voucher_paid_to_a_different_supplier_is_never_offered(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $billSupplier = Supplier::create(['company_id' => $company->id, 'name' => 'Asphalt Materials Co.']);
        $otherSupplier = Supplier::create(['company_id' => $company->id, 'name' => 'Transportation Fee Co.']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $billSupplier, 1150);
        $otherSupplierVoucher = $this->makeUnallocatedVoucher($company, $bank, $otherSupplier, 1150);

        $page = $this->actingAs($owner)->get(route('app.bills.show', $bill));
        $page->assertOk()->assertDontSee($otherSupplierVoucher->voucher_number);

        $response = $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), [
            'payments' => [$otherSupplierVoucher->id => ['amount' => 1150]],
        ]);
        $response->assertSessionHasErrors('payments');
        $this->assertSame(0.0, (float) $bill->fresh()->amount_paid);
    }

    /**
     * "If I select a 10,000 SAR payment for an 8,000 SAR bill, I need to
     * be able to type in 8,000... leaving 2,000 for another bill."
     */
    public function test_a_voucher_can_be_partially_linked_leaving_the_rest_for_another_bill(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier, 8000);
        $otherBill = $this->makeBill($company, $supplier, 2000);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 10000);

        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), ['payments' => [$voucher->id => ['amount' => 8000]]])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(8000.0, (float) $bill->fresh()->amount_paid);
        $this->assertTrue($bill->fresh()->isFullyPaid());

        // The remaining 2,000 must still be offered — to this other bill.
        $page = $this->actingAs($owner)->get(route('app.bills.show', $otherBill));
        $page->assertOk()->assertSee($voucher->voucher_number);

        $this->actingAs($owner)->post(route('app.bills.link-payment', $otherBill), ['payments' => [$voucher->id => ['amount' => 2000]]])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(2000.0, (float) $otherBill->fresh()->amount_paid);
        $this->assertSame(2, BillPaymentAllocation::where('payment_voucher_id', $voucher->id)->count());
        $this->assertSame(10000.0, (float) BillPaymentAllocation::where('payment_voucher_id', $voucher->id)->sum('amount'));
    }

    public function test_a_requested_amount_above_what_actually_remains_is_capped_not_rejected(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier, 6000);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 10000);

        // First bill claims 8,000, leaving 2,000 remaining on the voucher.
        $firstBill = $this->makeBill($company, $supplier, 8000);
        $this->actingAs($owner)->post(route('app.bills.link-payment', $firstBill), ['payments' => [$voucher->id => ['amount' => 8000]]])
            ->assertSessionDoesntHaveErrors();

        // A second request asking for more than the 2,000 actually left
        // is capped to what's really available, not rejected outright —
        // the browser's own stale "remaining" figure never overrides
        // what the server just recomputed.
        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), ['payments' => [$voucher->id => ['amount' => 5000]]])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(2000.0, (float) $bill->fresh()->amount_paid);
    }

    public function test_the_show_page_lists_date_voucher_number_total_allocated_and_remaining(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Al Jeul Building Materials']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $bill = $this->makeBill($company, $supplier, 6000);
        $otherBill = $this->makeBill($company, $supplier, 4000);
        $voucher = $this->makeUnallocatedVoucher($company, $bank, $supplier, 10000);

        $this->actingAs($owner)->post(route('app.bills.link-payment', $otherBill), ['payments' => [$voucher->id => ['amount' => 4000]]])
            ->assertSessionDoesntHaveErrors();

        $page = $this->actingAs($owner)->get(route('app.bills.show', $bill));

        $page->assertOk();
        $page->assertSee($voucher->date->format('Y-m-d'));
        $page->assertSee($voucher->voucher_number);
        $page->assertSee($supplier->name);
        $page->assertSee(number_format(10000, 2));
        $page->assertSee(number_format(4000, 2));
        $page->assertSee(number_format(6000, 2));
    }
}
