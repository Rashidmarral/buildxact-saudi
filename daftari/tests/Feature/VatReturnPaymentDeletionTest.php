<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\VatReturnPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * External accounts review finding (EX-08/EX-09): a SADAD payment
 * recorded with the wrong date/amount had no way to be corrected on
 * its own — only deleting (and rebuilding from scratch) the whole VAT
 * return period. Only the most recent payment on a period can be
 * removed, since recordSadadPayment() already refuses to accept a new
 * payment once the period is fully paid — payments are always created
 * in a strictly increasing order, so undoing the latest one is always
 * safe.
 */
class VatReturnPaymentDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'VAT Payment Delete Co.', 'slug' => 'vat-del-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makePeriod(Company $company, User $owner, array $overrides = []): VatReturnPeriod
    {
        return $company->vatReturnPeriods()->create(array_merge([
            'created_by' => $owner->id, 'period_start' => '2026-07-01', 'period_end' => '2026-09-30',
            'output_tax' => 1000, 'input_tax_purchases' => 300, 'expense_tax' => 100, 'net_recoverable_input_tax' => 400,
            'credit_brought_forward' => 100, 'amount_payable' => 500, 'credit_carried_forward' => 0,
        ], $overrides));
    }

    public function test_deleting_the_only_payment_reverses_its_ledger_entry_and_lets_it_be_recorded_again(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 500, 'paid_at' => '2026-10-06',
        ])->assertSessionDoesntHaveErrors();

        $payment = $period->fresh()->payments->first();
        $this->assertSame(0.0, $period->fresh()->remainingBalance());

        $this->actingAs($owner)->delete(route('app.reports.vat-returns.payments.destroy', [$period, $payment]))
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(500.0, $period->fresh()->remainingBalance());
        $this->assertSame(0, JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_payment')->count());
        // The netting entry is tied to the period's own filing, not to any
        // one payment — it must survive the payment's deletion.
        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_netting')->count());

        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 500, 'paid_at' => '2026-10-05',
        ])->assertSessionDoesntHaveErrors();
        $this->assertSame(0.0, $period->fresh()->remainingBalance());
    }

    public function test_deleting_an_overpayment_reverses_the_cash_credit_carried_forward(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 600, 'paid_at' => '2026-10-05',
        ])->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(100.0, (float) $period->fresh()->cash_credit_carried_forward, 0.01);
        $payment = $period->fresh()->payments->first();

        $this->actingAs($owner)->delete(route('app.reports.vat-returns.payments.destroy', [$period, $payment]))
            ->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(0.0, (float) $period->fresh()->cash_credit_carried_forward, 0.01);
    }

    public function test_only_the_most_recent_payment_can_be_deleted(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 300, 'paid_at' => '2026-10-05',
        ])->assertSessionDoesntHaveErrors();
        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 200, 'paid_at' => '2026-10-20',
        ])->assertSessionDoesntHaveErrors();

        [$firstPayment, $secondPayment] = $period->fresh()->payments->sortBy('id')->values();

        $this->actingAs($owner)->delete(route('app.reports.vat-returns.payments.destroy', [$period, $firstPayment]))
            ->assertSessionHasErrors('payment');

        $this->assertSame(2, $period->fresh()->payments()->count());

        $this->actingAs($owner)->delete(route('app.reports.vat-returns.payments.destroy', [$period, $secondPayment]))
            ->assertSessionDoesntHaveErrors();

        $this->assertSame(1, $period->fresh()->payments()->count());
    }

    public function test_a_payment_belonging_to_another_period_is_rejected(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $periodA = $this->makePeriod($company, $owner);
        $periodB = $this->makePeriod($company, $owner, ['period_start' => '2026-10-01', 'period_end' => '2026-12-31']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $periodA), [
            'bank_account_id' => $bank->id, 'amount' => 500, 'paid_at' => '2026-10-06',
        ]);
        $paymentA = $periodA->fresh()->payments->first();

        $this->actingAs($owner)->delete(route('app.reports.vat-returns.payments.destroy', [$periodB, $paymentA]))
            ->assertNotFound();
    }
}
