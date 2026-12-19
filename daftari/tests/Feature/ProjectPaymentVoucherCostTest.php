<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Company;
use App\Models\PaymentVoucher;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "many payment vouchers like payment out for a project but on project
 * details page it only shows linked bill, quotation, expenses don't
 * link the payment vouchers... because of this project dashboard too
 * much profit" — Project::costs() never read paymentVouchers() at all,
 * so a direct payment out for a project with no Bill ever raised for it
 * (a sub-vendor or labourer paid straight from an account) was invisible
 * to the margin calculation entirely. A voucher that DOES settle a Bill
 * must still be excluded here — that Bill's own total already counts as
 * a cost the moment it's posted, so counting the voucher too would
 * double it.
 */
class ProjectPaymentVoucherCostTest extends TestCase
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

    private function makeProject(Company $company): Project
    {
        return Project::create(['company_id' => $company->id, 'code' => 'PRJ-'.uniqid(), 'name' => 'Jamum', 'status' => 'active']);
    }

    private function makeBank(Company $company): BankAccount
    {
        return BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
    }

    public function test_a_standalone_payment_voucher_with_no_bill_counts_fully_as_a_project_cost(): void
    {
        $company = $this->makeCompany();
        $project = $this->makeProject($company);
        $bank = $this->makeBank($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Labour Contractor']);

        $voucher = PaymentVoucher::create([
            'company_id' => $company->id, 'bank_account_id' => $bank->id, 'project_id' => $project->id,
            'party_type' => 'supplier', 'supplier_id' => $supplier->id,
            'voucher_number' => 'PV-1', 'date' => now(), 'payee_name' => $supplier->name,
            'amount' => 15000, 'method' => 'bank_transfer', 'status' => 'issued',
        ]);
        app(LedgerPostingService::class)->postPaymentVoucher($voucher);

        $this->assertEqualsWithDelta(15000.0, $project->fresh()->directPaymentVoucherCosts(), 0.01);
        $this->assertEqualsWithDelta(15000.0, $project->fresh()->costs(), 0.01);
    }

    public function test_a_voucher_that_fully_settles_a_bill_via_bill_id_is_not_double_counted(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $project = $this->makeProject($company);
        $bank = $this->makeBank($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Steel Supplier']);

        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'project_id' => $project->id,
            'bill_number' => 'BILL-1', 'bill_date' => now(), 'status' => 'posted', 'currency' => 'SAR',
            'subtotal' => 20000, 'vat_total' => 0, 'total' => 20000,
        ]);
        app(LedgerPostingService::class)->postBillPosted($bill);

        $voucher = PaymentVoucher::create([
            'company_id' => $company->id, 'bank_account_id' => $bank->id, 'project_id' => $project->id, 'bill_id' => $bill->id,
            'party_type' => 'supplier', 'supplier_id' => $supplier->id,
            'voucher_number' => 'PV-2', 'date' => now(), 'payee_name' => $supplier->name,
            'amount' => 20000, 'method' => 'bank_transfer', 'status' => 'issued', 'created_by' => $owner->id,
        ]);
        app(LedgerPostingService::class)->postPaymentVoucher($voucher);

        // The bill's own 20,000 total already counts once — the voucher
        // that paid it in full must add nothing on top.
        $this->assertEqualsWithDelta(0.0, $project->fresh()->directPaymentVoucherCosts(), 0.01);
        $this->assertEqualsWithDelta(20000.0, $project->fresh()->costs(), 0.01);
    }

    public function test_a_voucher_partially_linked_to_a_bill_only_counts_its_unallocated_remainder(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $project = $this->makeProject($company);
        $bank = $this->makeBank($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Asphalt Co.']);

        $bill = Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'project_id' => $project->id,
            'bill_number' => 'BILL-2', 'bill_date' => now(), 'status' => 'posted', 'currency' => 'SAR',
            'subtotal' => 8000, 'vat_total' => 0, 'total' => 8000,
        ]);
        app(LedgerPostingService::class)->postBillPosted($bill);

        // A 10,000 voucher, only 8,000 of which is linked to this bill —
        // the other 2,000 is a genuine, otherwise-invisible direct cost
        // (e.g. it settled something else entirely outside this project).
        $voucher = PaymentVoucher::create([
            'company_id' => $company->id, 'bank_account_id' => $bank->id, 'project_id' => $project->id,
            'party_type' => 'supplier', 'supplier_id' => $supplier->id,
            'voucher_number' => 'PV-3', 'date' => now(), 'payee_name' => $supplier->name,
            'amount' => 10000, 'method' => 'bank_transfer', 'status' => 'issued', 'created_by' => $owner->id,
        ]);
        app(LedgerPostingService::class)->postPaymentVoucher($voucher);

        $this->actingAs($owner)->post(route('app.bills.link-payment', $bill), [
            'payments' => [$voucher->id => ['amount' => 8000]],
        ])->assertSessionDoesntHaveErrors();

        // Bill's own 8,000 (once) + the voucher's unallocated 2,000.
        $this->assertEqualsWithDelta(2000.0, $project->fresh()->directPaymentVoucherCosts(), 0.01);
        $this->assertEqualsWithDelta(10000.0, $project->fresh()->costs(), 0.01);
    }

    public function test_the_project_page_lists_linked_payment_vouchers(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $project = $this->makeProject($company);
        $bank = $this->makeBank($company);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Labour Contractor']);

        $voucher = PaymentVoucher::create([
            'company_id' => $company->id, 'bank_account_id' => $bank->id, 'project_id' => $project->id,
            'party_type' => 'supplier', 'supplier_id' => $supplier->id,
            'voucher_number' => 'PV-9', 'date' => now(), 'payee_name' => $supplier->name,
            'amount' => 4500, 'method' => 'bank_transfer', 'status' => 'issued', 'created_by' => $owner->id,
        ]);
        app(LedgerPostingService::class)->postPaymentVoucher($voucher);

        $response = $this->actingAs($owner)->get(route('app.projects.show', $project));

        $response->assertOk();
        $response->assertSee('PV-9');
        $response->assertSee('Labour Contractor');
        $response->assertSee(Money::format(4500));
    }
}
