<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountMappingBranchOverride;
use App\Models\Bill;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PurchaseReturn;
use App\Models\SubcontractorDeduction;
use App\Models\Supplier;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every sibling posting method that creates/reverses a purchase-side
 * document threads its own branch_id through to AccountMapping::resolve()
 * so a branch's own mapped override (ACCOUNTS_PAYABLE,
 * DEFAULT_OPERATING_EXPENSES, VAT_INPUT) wins over the company-wide
 * default — postBillPosted() does this correctly. postPurchaseReturn()
 * and postSubcontractorDeduction() never read branch_id at all, so a
 * return/deduction against a bill in a branch with its own mapped
 * accounts posted into the company-wide defaults instead — permanently
 * leaving the branch-specific accounts overstated (the return never
 * netted against them) and polluting the defaults with activity that
 * belongs to another branch.
 */
class PurchaseReturnBranchMappingTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create(['company_id' => $company->id, 'name' => $name]);
    }

    private function makeSupplier(Company $company): Supplier
    {
        return Supplier::create(['company_id' => $company->id, 'type' => 'company', 'name' => 'Jeddah Supplier']);
    }

    private function makeBill(Company $company, Branch $branch, Supplier $supplier): Bill
    {
        return Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
            'bill_number' => 'BILL-00001', 'bill_date' => now()->toDateString(), 'status' => 'posted',
            'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150, 'currency' => 'SAR',
        ]);
    }

    public function test_a_purchase_return_under_a_branch_with_an_override_posts_to_the_branchs_own_accounts(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Jeddah Branch');
        $supplier = $this->makeSupplier($company);

        // Not ACCOUNTS_PAYABLE: payableAccount() prefers the supplier's own
        // dedicated AP sub-account (Supplier::glAccount()) over the mapped
        // ACCOUNTS_PAYABLE key entirely, for every posting method alike —
        // branch overrides only ever apply to DEFAULT_OPERATING_EXPENSES/
        // VAT_INPUT here, same as postBillPosted().
        $branchExpense = Account::create(['company_id' => $company->id, 'code' => '5001', 'name' => 'Jeddah Operating Expenses', 'type' => 'expense', 'normal_balance' => 'debit']);
        $branchVatInput = Account::create(['company_id' => $company->id, 'code' => '1301', 'name' => 'Jeddah VAT Input', 'type' => 'asset', 'normal_balance' => 'debit']);

        AccountMappingBranchOverride::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'key' => 'DEFAULT_OPERATING_EXPENSES', 'account_id' => $branchExpense->id]);
        AccountMappingBranchOverride::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'key' => 'VAT_INPUT', 'account_id' => $branchVatInput->id]);

        $bill = $this->makeBill($company, $branch, $supplier);
        $purchaseReturn = PurchaseReturn::create([
            'company_id' => $company->id, 'bill_id' => $bill->id, 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
            'return_number' => 'PR-00001', 'issue_date' => now()->toDateString(), 'status' => 'issued',
            'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150, 'currency' => 'SAR',
        ]);

        $entry = app(LedgerPostingService::class)->postPurchaseReturn($purchaseReturn);

        $defaultExpense = AccountMapping::resolve($company->id, 'DEFAULT_OPERATING_EXPENSES');
        $defaultVatInput = AccountMapping::resolve($company->id, 'VAT_INPUT');

        $this->assertNotNull($entry);
        $this->assertEqualsWithDelta(1000, $entry->lines->where('account_id', $branchExpense->id)->sum('credit'), 0.01);
        $this->assertEqualsWithDelta(150, $entry->lines->where('account_id', $branchVatInput->id)->sum('credit'), 0.01);
        $this->assertEqualsWithDelta(0, $entry->lines->where('account_id', $defaultExpense->id)->sum('credit'), 0.01);
        $this->assertEqualsWithDelta(0, $entry->lines->where('account_id', $defaultVatInput->id)->sum('credit'), 0.01);
    }

    public function test_a_purchase_return_under_a_branch_with_no_override_still_posts_to_the_company_default(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Riyadh Branch');
        $supplier = $this->makeSupplier($company);

        $bill = $this->makeBill($company, $branch, $supplier);
        $purchaseReturn = PurchaseReturn::create([
            'company_id' => $company->id, 'bill_id' => $bill->id, 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
            'return_number' => 'PR-00001', 'issue_date' => now()->toDateString(), 'status' => 'issued',
            'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150, 'currency' => 'SAR',
        ]);

        $entry = app(LedgerPostingService::class)->postPurchaseReturn($purchaseReturn);

        $defaultExpense = AccountMapping::resolve($company->id, 'DEFAULT_OPERATING_EXPENSES');
        $this->assertEqualsWithDelta(1000, $entry->lines->where('account_id', $defaultExpense->id)->sum('credit'), 0.01);
    }

    public function test_a_subcontractor_deduction_under_a_branch_with_an_override_posts_to_the_branchs_own_accounts(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Jeddah Branch');
        $supplier = $this->makeSupplier($company);

        $branchExpense = Account::create(['company_id' => $company->id, 'code' => '5001', 'name' => 'Jeddah Operating Expenses', 'type' => 'expense', 'normal_balance' => 'debit']);

        AccountMappingBranchOverride::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'key' => 'DEFAULT_OPERATING_EXPENSES', 'account_id' => $branchExpense->id]);

        $bill = $this->makeBill($company, $branch, $supplier);
        $deduction = SubcontractorDeduction::create([
            'company_id' => $company->id, 'bill_id' => $bill->id, 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
            'deduction_number' => 'SD-00001', 'issue_date' => now()->toDateString(), 'status' => 'issued', 'reason' => 'Materials supplied',
            'amount' => 500, 'currency' => 'SAR',
        ]);

        $entry = app(LedgerPostingService::class)->postSubcontractorDeduction($deduction);

        $defaultExpense = AccountMapping::resolve($company->id, 'DEFAULT_OPERATING_EXPENSES');

        $this->assertNotNull($entry);
        $this->assertEqualsWithDelta(500, $entry->lines->where('account_id', $branchExpense->id)->sum('credit'), 0.01);
        $this->assertEqualsWithDelta(0, $entry->lines->where('account_id', $defaultExpense->id)->sum('credit'), 0.01);
    }
}
