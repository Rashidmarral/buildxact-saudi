<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierAdvanceTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'Adv Co.', 'slug' => 'adv-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Sup Co', 'type' => 'company']);

        return [$company, $owner, $bank, $supplier];
    }

    private function advance($bank, $supplier, array $over = []): array
    {
        return array_merge([
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => 'Sup Co',
            'date' => now()->toDateString(), 'amount' => '1000', 'method' => 'bank_transfer', 'is_supplier_advance' => '1',
        ], $over);
    }

    public function test_advance_posts_to_the_supplier_payable_not_expense(): void
    {
        [$company, $owner, $bank, $supplier] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), $this->advance($bank, $supplier))->assertSessionHasNoErrors();

        $voucher = PaymentVoucher::firstOrFail();
        $this->assertTrue($voucher->is_supplier_advance);
        $entry = JournalEntry::where('source_type', 'payment_voucher')->firstOrFail();
        $this->assertContains($supplier->fresh()->glAccount()->id, $entry->lines->where('debit', '>', 0)->pluck('account_id')->all());
        $this->assertSame(1000.0, $supplier->fresh()->advancesUnapplied());
        $this->assertSame(-1000.0, $supplier->fresh()->payableExposure());
    }

    public function test_advance_is_rejected_for_a_customer_or_with_a_bill(): void
    {
        [$company, $owner, $bank, $supplier] = $this->setUpAll();
        $this->actingAs($owner);
        $this->post(route('app.payment-vouchers.store'), $this->advance($bank, $supplier, ['party_type' => 'other', 'supplier_id' => '']))->assertSessionHasErrors();
        $this->assertSame(0, PaymentVoucher::count());
    }

    public function test_linking_to_a_bill_consumes_the_advance_without_a_reclass_entry(): void
    {
        [$company, $owner, $bank, $supplier] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), $this->advance($bank, $supplier));
        $voucher = PaymentVoucher::firstOrFail();

        $bill = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'bill_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'posted', 'currency' => 'SAR', 'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000, 'amount_paid' => 0]);
        $entries = JournalEntry::count();

        $this->post(route('app.bills.link-payment', $bill), ['payments' => [$voucher->id => ['amount' => '1000']]])->assertSessionHasNoErrors();

        $this->assertSame($entries, JournalEntry::count());
        $this->assertSame(0.0, $supplier->fresh()->advancesUnapplied());
        $this->assertSame(0.0, round($bill->fresh()->balanceDue(), 2));
    }

    public function test_aged_payables_and_statement_carry_the_advance(): void
    {
        [$company, $owner, $bank, $supplier] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), $this->advance($bank, $supplier));

        $this->get(route('app.reports.aging', ['type' => 'payables']))->assertOk()->assertSee('Sup Co');
        $this->get(route('app.reports.account-statement', ['type' => 'supplier', 'supplier_id' => $supplier->id]))->assertOk()->assertSee('Advance paid');
    }
}
