<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Company;
use App\Models\JournalEntryLine;
use App\Models\Supplier;
use App\Models\SubcontractorDeduction;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A subcontractor deduction debits Accounts Payable the moment it is issued,
 * but the bill kept showing its full amount — so the bill, the payables
 * aging and the supplier screens overstated what is owed, the same mismatch
 * purchase returns had.
 */
class BillBalanceAfterSubcontractorDeductionTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'Sub Co.', 'slug' => 'sc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Subcontractor']);
        $bill = $this->postBill($owner, $supplier, 'B-1', 1000);

        return [$company, $owner, $supplier, $bill];
    }

    private function postBill(User $owner, Supplier $supplier, string $number, float $total): Bill
    {
        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'bill_number' => $number,
            'status' => 'draft', 'bill_date' => now()->toDateString(), 'subtotal' => $total, 'vat_total' => 0, 'total' => $total,
        ]);
        BillItem::create(['bill_id' => $bill->id, 'description' => 'Works', 'quantity' => 1, 'unit_price' => $total, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => $total]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        return $bill->fresh();
    }

    private function deduct(Company $company, Bill $bill, float $amount, string $status = 'issued'): SubcontractorDeduction
    {
        $deduction = SubcontractorDeduction::create([
            'company_id' => $company->id, 'bill_id' => $bill->id, 'supplier_id' => $bill->supplier_id,
            'deduction_number' => 'SD-'.uniqid(), 'issue_date' => now()->toDateString(), 'reason' => 'Materials supplied',
            'status' => $status, 'amount' => $amount, 'currency' => 'SAR', 'exchange_rate' => 1,
        ]);
        if ($status === 'issued') {
            app(LedgerPostingService::class)->postSubcontractorDeduction($deduction);
        }

        return $deduction;
    }

    private function payable(Company $company): float
    {
        // Each supplier has its own payable sub-account.
        $supplier = Supplier::where('company_id', $company->id)->first();
        $ap = $supplier->glAccount() ?? AccountMapping::resolve($company->id, 'ACCOUNTS_PAYABLE');

        return round(-(float) JournalEntryLine::withoutGlobalScopes()->where('account_id', $ap->id)->selectRaw('SUM(debit) - SUM(credit) as b')->value('b'), 2);
    }

    public function test_an_issued_deduction_reduces_what_is_still_owed_on_the_bill(): void
    {
        [$company, , , $bill] = $this->setUpAll();
        $this->assertSame(1000.0, $bill->balanceDue());

        $this->deduct($company, $bill, 300);

        $this->assertSame(700.0, $bill->fresh()->balanceDue());
        $this->assertSame('unpaid', $bill->fresh()->paymentStatus());
        $this->assertSame(700.0, $this->payable($company));
    }

    public function test_a_voided_deduction_does_not_count(): void
    {
        [$company, , , $bill] = $this->setUpAll();

        $this->deduct($company, $bill, 300, 'void');

        $this->assertSame(1000.0, $bill->fresh()->balanceDue());
    }

    public function test_a_fully_deducted_bill_counts_as_settled(): void
    {
        [$company, , , $bill] = $this->setUpAll();

        $this->deduct($company, $bill, 1000);

        $this->assertSame(0.0, $bill->fresh()->balanceDue());
        $this->assertSame('paid', $bill->fresh()->paymentStatus());
    }

    public function test_the_payables_aging_total_matches_the_ledger(): void
    {
        [$company, $owner, , $bill] = $this->setUpAll();
        $this->deduct($company, $bill, 300);

        $response = $this->actingAs($owner)->get(route('app.reports.aging', ['type' => 'payables']));
        $response->assertOk();

        $rows = collect($response->viewData('rows') ?? []);
        $total = $response->viewData('totals')['total'] ?? $rows->sum('total');
        $this->assertEqualsWithDelta($this->payable($company), (float) $total, 0.01);
    }

    public function test_a_payment_above_the_remaining_balance_is_refused(): void
    {
        [$company, $owner, , $bill] = $this->setUpAll();
        $bank = \App\Models\BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 100000]);
        $this->deduct($company, $bill, 300);

        $payload = [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $bill->supplier_id, 'bill_id' => $bill->id,
            'payee_name' => 'Subcontractor', 'amount' => 800, 'date' => now()->toDateString(), 'method' => 'cash',
        ];
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), $payload)->assertSessionHasErrors('amount');
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), array_merge($payload, ['amount' => 700]))->assertSessionDoesntHaveErrors();

        $this->assertSame('paid', $bill->fresh()->paymentStatus());
    }
}
