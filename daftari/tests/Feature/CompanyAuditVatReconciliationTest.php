<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VatReturnPeriod;
use App\Services\Audit\CompanyAuditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Compare the total VAT Output and Input for the year with the amounts
 * filed in ZATCA returns, flag differences" — docs/audit/VAT_
 * RECONCILIATION_GUIDE.md already documented this as a known, unfixed
 * gap: a filed VatReturnPeriod's output_tax/input_tax_purchases freezes
 * whatever the books said at filing time, and nothing ever re-checks it
 * against what the books say now (an invoice edited or voided after
 * filing, a late bill, …). Adds that comparison as a new Company Audit
 * section.
 */
class CompanyAuditVatReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(array $overrides = []): Company
    {
        $company = Company::create(array_merge(['name' => 'VAT Co.', 'slug' => 'vat-'.uniqid(), 'vat_number' => '300012345600003'], $overrides));
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function makeInvoice(Company $company, string $date, float $vatTotal): Invoice
    {
        $client = Client::create(['company_id' => $company->id, 'name' => 'Client '.uniqid()]);

        return Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'type' => 'standard', 'status' => 'sent', 'issue_date' => $date, 'currency' => $company->currency,
            'subtotal' => $vatTotal * 100 / 15, 'discount_total' => 0, 'vat_total' => $vatTotal, 'total' => $vatTotal * 100 / 15 + $vatTotal,
        ]);
    }

    private function makeBill(Company $company, string $date, float $vatTotal): Bill
    {
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier '.uniqid()]);

        return Bill::create([
            'company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-'.uniqid(),
            'status' => 'posted', 'bill_date' => $date,
            'subtotal' => $vatTotal * 100 / 15, 'vat_total' => $vatTotal, 'total' => $vatTotal * 100 / 15 + $vatTotal,
        ]);
    }

    public function test_the_section_is_skipped_when_the_company_has_never_filed_a_vat_return(): void
    {
        $company = $this->makeCompany();
        $this->makeInvoice($company, now()->toDateString(), 1500);

        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $this->assertNull(collect($result['sections'])->firstWhere('key', 'vat_reconciliation'));
    }

    public function test_the_section_is_skipped_for_a_company_with_no_vat_number(): void
    {
        $company = $this->makeCompany(['vat_number' => null]);
        VatReturnPeriod::create([
            'company_id' => $company->id, 'period_start' => now()->startOfYear(), 'period_end' => now()->startOfYear()->addMonths(2)->endOfMonth(),
            'output_tax' => 1500, 'input_tax_purchases' => 0, 'expense_tax' => 0, 'net_recoverable_input_tax' => 0,
            'credit_brought_forward' => 0, 'amount_payable' => 1500, 'credit_carried_forward' => 0,
        ]);

        $result = app(CompanyAuditService::class)->run($company, now()->startOfYear(), now()->endOfYear());

        $this->assertNull(collect($result['sections'])->firstWhere('key', 'vat_reconciliation'));
    }

    public function test_a_filed_period_matching_the_books_is_not_flagged(): void
    {
        $company = $this->makeCompany();
        $from = now()->startOfYear();
        $this->makeInvoice($company, $from->copy()->addDays(10)->toDateString(), 1500);

        VatReturnPeriod::create([
            'company_id' => $company->id, 'period_start' => $from, 'period_end' => $from->copy()->addMonths(2)->endOfMonth(),
            'output_tax' => 1500, 'input_tax_purchases' => 0, 'expense_tax' => 0, 'net_recoverable_input_tax' => 0,
            'credit_brought_forward' => 0, 'amount_payable' => 1500, 'credit_carried_forward' => 0,
        ]);

        $result = app(CompanyAuditService::class)->run($company, $from, now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'vat_reconciliation');
        $this->assertSame('ok', $section['status']);
        $this->assertTrue($section['items']->isEmpty());
    }

    public function test_an_invoice_added_after_filing_creates_an_output_tax_variance(): void
    {
        $company = $this->makeCompany();
        $from = now()->startOfYear();

        VatReturnPeriod::create([
            'company_id' => $company->id, 'period_start' => $from, 'period_end' => $from->copy()->addMonths(2)->endOfMonth(),
            'output_tax' => 1500, 'input_tax_purchases' => 0, 'expense_tax' => 0, 'net_recoverable_input_tax' => 0,
            'credit_brought_forward' => 0, 'amount_payable' => 1500, 'credit_carried_forward' => 0,
        ]);

        // Entered after the period was filed — the books now say 2,500
        // of output tax for the same span the filed return claims 1,500.
        $this->makeInvoice($company, $from->copy()->addDays(10)->toDateString(), 1500);
        $this->makeInvoice($company, $from->copy()->addDays(20)->toDateString(), 1000);

        $result = app(CompanyAuditService::class)->run($company, $from, now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'vat_reconciliation');
        $this->assertSame('warning', $section['status']);
        $this->assertTrue($section['items']->contains(fn ($item) => str_contains($item['label'], '1,500.00') && str_contains($item['label'], '2,500.00')));
    }

    public function test_an_input_tax_variance_from_an_unfiled_bill_is_flagged(): void
    {
        $company = $this->makeCompany();
        $from = now()->startOfYear();

        VatReturnPeriod::create([
            'company_id' => $company->id, 'period_start' => $from, 'period_end' => $from->copy()->addMonths(2)->endOfMonth(),
            'output_tax' => 0, 'input_tax_purchases' => 0, 'expense_tax' => 0, 'net_recoverable_input_tax' => 0,
            'credit_brought_forward' => 0, 'amount_payable' => 0, 'credit_carried_forward' => 0,
        ]);

        $this->makeBill($company, $from->copy()->addDays(5)->toDateString(), 450);

        $result = app(CompanyAuditService::class)->run($company, $from, now()->endOfYear());

        $section = collect($result['sections'])->firstWhere('key', 'vat_reconciliation');
        $this->assertSame('warning', $section['status']);
        $this->assertTrue($section['items']->contains(fn ($item) => str_contains($item['label'], 'Input tax') && str_contains($item['label'], '450.00')));
    }

    public function test_the_section_renders_on_the_audit_page(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $from = now()->startOfYear();

        VatReturnPeriod::create([
            'company_id' => $company->id, 'period_start' => $from, 'period_end' => $from->copy()->addMonths(2)->endOfMonth(),
            'output_tax' => 1500, 'input_tax_purchases' => 0, 'expense_tax' => 0, 'net_recoverable_input_tax' => 0,
            'credit_brought_forward' => 0, 'amount_payable' => 1500, 'credit_carried_forward' => 0,
        ]);
        $this->makeInvoice($company, $from->copy()->addDays(10)->toDateString(), 2500);

        $response = $this->actingAs($owner)->get(route('app.audit.index'));

        $response->assertOk();
        $response->assertSee(__('VAT reconciliation'));
        $response->assertSee(route('app.reports.vat-returns.index'), false);
    }
}
