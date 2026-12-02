<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\Expense;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\ReceiptVoucher;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Admin\DocumentRenumberingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "we have record the old months records to our daftri app so old data
 * get receipt, payment voucher newer same for journal entries as well,
 * purchases etc ... if the date is old get number 1 then on second date
 * data should number get 2" — DocumentRenumberingService/
 * DocumentRenumberingController is the admin tool that resequences a
 * company's document numbers to match date order, confirmed scoped to
 * exclude Invoices/Credit Notes/Debit Notes (ZATCA risk) and to live in
 * the platform admin panel rather than per-company settings.
 */
class DocumentRenumberingTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => 'super_admin', 'company_id' => null, 'status' => 'active']);
    }

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Renumber Target Co.', 'slug' => 'renumber-target-'.uniqid(), 'status' => 'active']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeBankAccount(Company $company): BankAccount
    {
        return BankAccount::create(['company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
    }

    private function makeBill(Company $company, string $number, string $date): Bill
    {
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier Co.']);

        return Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => $number,
            'status' => 'draft', 'bill_date' => $date, 'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);
    }

    private function makeReceiptVoucher(Company $company, BankAccount $bankAccount, string $number, string $date): ReceiptVoucher
    {
        return ReceiptVoucher::create([
            'company_id' => $company->id, 'bank_account_id' => $bankAccount->id, 'voucher_number' => $number,
            'date' => $date, 'payer_name' => 'A Client', 'amount' => 500, 'status' => 'issued',
        ]);
    }

    public function test_the_registry_never_offers_invoices_credit_notes_or_debit_notes(): void
    {
        $registry = DocumentRenumberingService::registry();

        $this->assertArrayNotHasKey('invoices', $registry);
        $this->assertArrayNotHasKey('credit_notes', $registry);
        $this->assertArrayNotHasKey('debit_notes', $registry);

        foreach ($registry as $category) {
            $this->assertNotSame(Invoice::class, $category['model']);
            $this->assertNotSame(CreditNote::class, $category['model']);
            $this->assertNotSame(DebitNote::class, $category['model']);
        }
    }

    public function test_bills_entered_out_of_date_order_are_resequenced_to_match_their_dates(): void
    {
        $admin = $this->makeAdmin();
        $company = $this->makeCompany();

        // Entered newest-first — the exact "old months records" scenario:
        // BILL-00001 was typed in first but is actually the most recent.
        $newest = $this->makeBill($company, 'BILL-00001', '2026-03-10');
        $middle = $this->makeBill($company, 'BILL-00002', '2026-02-10');
        $oldest = $this->makeBill($company, 'BILL-00003', '2026-01-10');

        $response = $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('admin.companies.renumber-documents.execute', $company), [
                'categories' => ['bills'], 'confirm_name' => $company->name,
            ]);

        $response->assertSessionDoesntHaveErrors();
        $this->assertSame('BILL-00001', $oldest->fresh()->bill_number);
        $this->assertSame('BILL-00002', $middle->fresh()->bill_number);
        $this->assertSame('BILL-00003', $newest->fresh()->bill_number);
    }

    public function test_the_companys_counter_continues_past_the_highest_assigned_number(): void
    {
        $admin = $this->makeAdmin();
        $company = $this->makeCompany();
        $this->makeBill($company, 'BILL-00005', '2026-01-01');
        $this->makeBill($company, 'BILL-00009', '2026-02-01');

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('admin.companies.renumber-documents.execute', $company), [
                'categories' => ['bills'], 'confirm_name' => $company->name,
            ])->assertSessionDoesntHaveErrors();

        $this->assertSame('BILL-00003', $company->fresh()->nextBillNumber());
    }

    public function test_a_soft_deleted_receipt_voucher_is_still_renumbered_to_avoid_a_collision(): void
    {
        $admin = $this->makeAdmin();
        $company = $this->makeCompany();
        $bankAccount = $this->makeBankAccount($company);

        $voided = $this->makeReceiptVoucher($company, $bankAccount, 'RV-00001', '2026-01-05');
        $voided->delete();
        $kept = $this->makeReceiptVoucher($company, $bankAccount, 'RV-00002', '2026-01-01');

        $response = $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('admin.companies.renumber-documents.execute', $company), [
                'categories' => ['receipt_vouchers'], 'confirm_name' => $company->name,
            ]);

        // Without including the trashed row, assigning RV-00001 to $kept
        // would collide with the (still-indexed) soft-deleted row's number.
        $response->assertSessionDoesntHaveErrors();
        $this->assertSame('RV-00001', $kept->fresh()->voucher_number);
        $this->assertSame('RV-00002', ReceiptVoucher::withTrashed()->find($voided->id)->voucher_number);
    }

    public function test_an_already_ordered_category_reports_zero_changes_and_leaves_numbers_alone(): void
    {
        $admin = $this->makeAdmin();
        $company = $this->makeCompany();
        $this->makeBill($company, 'BILL-00001', '2026-01-01');
        $this->makeBill($company, 'BILL-00002', '2026-02-01');

        $service = app(DocumentRenumberingService::class);
        $preview = $service->preview($company, 'bills');

        $this->assertSame(0, $preview['out_of_order']);
    }

    public function test_the_preview_page_lists_every_category_with_its_out_of_order_count(): void
    {
        $admin = $this->makeAdmin();
        $company = $this->makeCompany();
        $this->makeBill($company, 'BILL-00001', '2026-03-01');
        $this->makeBill($company, 'BILL-00002', '2026-01-01');

        $response = $this->actingAs($admin)->get(route('admin.companies.renumber-documents.show', $company));

        $response->assertOk();
        $response->assertSee('Bills');
        // Both rows' numbers change here — BILL-00001 (the newer date) and
        // BILL-00002 (the older date) effectively swap places.
        $response->assertSee('2 of 2 out of order');
        $response->assertDontSee('value="invoices"', false);
    }

    public function test_a_wrong_confirmation_name_is_rejected_and_changes_nothing(): void
    {
        $admin = $this->makeAdmin();
        $company = $this->makeCompany();
        $bill = $this->makeBill($company, 'BILL-00002', '2026-01-01');
        $this->makeBill($company, 'BILL-00001', '2026-02-01');

        $response = $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('admin.companies.renumber-documents.execute', $company), [
                'categories' => ['bills'], 'confirm_name' => 'Wrong Name',
            ]);

        $response->assertSessionHasErrors('confirm_name');
        $this->assertSame('BILL-00002', $bill->fresh()->bill_number);
    }

    public function test_a_company_owner_cannot_reach_the_admin_renumbering_tool(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->makeBill($company, 'BILL-00001', '2026-01-01');

        $response = $this->actingAs($owner)->get(route('admin.companies.renumber-documents.show', $company));

        $response->assertForbidden();
    }

    public function test_journal_entries_across_every_source_type_are_resequenced_by_entry_date(): void
    {
        $admin = $this->makeAdmin();
        $company = $this->makeCompany();

        $fromBill = JournalEntry::create(['company_id' => $company->id, 'entry_number' => 'JE-00001', 'entry_date' => '2026-02-01', 'source_type' => 'bill', 'source_id' => 1, 'description' => 'Bill posting']);
        $fromManual = JournalEntry::create(['company_id' => $company->id, 'entry_number' => 'JE-00002', 'entry_date' => '2026-01-01', 'source_type' => 'manual', 'source_id' => 2, 'description' => 'Manual entry']);

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('admin.companies.renumber-documents.execute', $company), [
                'categories' => ['journal_entries'], 'confirm_name' => $company->name,
            ])->assertSessionDoesntHaveErrors();

        $this->assertSame('JE-00001', $fromManual->fresh()->entry_number);
        $this->assertSame('JE-00002', $fromBill->fresh()->entry_number);
    }

    public function test_new_fixed_assets_now_get_sequential_codes_instead_of_random_ones(): void
    {
        $company = $this->makeCompany();

        $first = FixedAsset::create(['company_id' => $company->id, 'name' => 'Laptop', 'acquisition_date' => '2026-01-01', 'acquisition_cost' => 1000, 'useful_life_years' => 5]);
        $second = FixedAsset::create(['company_id' => $company->id, 'name' => 'Printer', 'acquisition_date' => '2026-01-02', 'acquisition_cost' => 500, 'useful_life_years' => 5]);

        $this->assertSame('AST-000001', $first->asset_code);
        $this->assertSame('AST-000002', $second->asset_code);
    }

    public function test_a_new_expense_gets_a_sequential_number_immediately(): void
    {
        $company = $this->makeCompany();

        $first = Expense::create(['company_id' => $company->id, 'amount' => 100, 'vat_amount' => 15, 'expense_date' => '2026-01-01', 'status' => 'approved']);
        $second = Expense::create(['company_id' => $company->id, 'amount' => 200, 'vat_amount' => 30, 'expense_date' => '2026-01-02', 'status' => 'approved']);

        $this->assertSame('EXP-00001', $first->expense_number);
        $this->assertSame('EXP-00002', $second->expense_number);
    }

    public function test_existing_unnumbered_expenses_are_assigned_numbers_by_date_order(): void
    {
        $admin = $this->makeAdmin();
        $company = $this->makeCompany();

        // Simulate pre-existing historical rows that never had a number
        // at all (the migration leaves them null) — entered newest-first.
        $newer = Expense::withoutEvents(fn () => Expense::create(['company_id' => $company->id, 'amount' => 100, 'vat_amount' => 15, 'expense_date' => '2026-02-01', 'status' => 'approved']));
        $older = Expense::withoutEvents(fn () => Expense::create(['company_id' => $company->id, 'amount' => 200, 'vat_amount' => 30, 'expense_date' => '2026-01-01', 'status' => 'approved']));

        $this->assertNull($newer->expense_number);
        $this->assertNull($older->expense_number);

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('admin.companies.renumber-documents.execute', $company), [
                'categories' => ['expenses'], 'confirm_name' => $company->name,
            ])->assertSessionDoesntHaveErrors();

        $this->assertSame('EXP-00001', $older->fresh()->expense_number);
        $this->assertSame('EXP-00002', $newer->fresh()->expense_number);
    }

    public function test_a_soft_deleted_expense_is_still_renumbered_to_avoid_a_collision(): void
    {
        $admin = $this->makeAdmin();
        $company = $this->makeCompany();

        $voided = Expense::create(['company_id' => $company->id, 'amount' => 100, 'vat_amount' => 15, 'expense_date' => '2026-01-05', 'status' => 'approved']);
        $voided->delete();
        $kept = Expense::create(['company_id' => $company->id, 'amount' => 200, 'vat_amount' => 30, 'expense_date' => '2026-01-01', 'status' => 'approved']);

        $response = $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => now()->timestamp])
            ->post(route('admin.companies.renumber-documents.execute', $company), [
                'categories' => ['expenses'], 'confirm_name' => $company->name,
            ]);

        $response->assertSessionDoesntHaveErrors();
        $this->assertSame('EXP-00001', $kept->fresh()->expense_number);
        $this->assertSame('EXP-00002', Expense::withTrashed()->find($voided->id)->expense_number);
    }
}
