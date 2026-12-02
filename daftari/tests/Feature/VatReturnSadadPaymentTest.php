<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\VatReturnPeriod;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Add a 'Record SADAD Payment' button. It must generate the Netting
 * Journal Entry (Debit VAT Output / Credit VAT Input) and the Payment
 * Entry (Debit VAT Output / Credit Bank), and show the remaining
 * balance" — a filed VatReturnPeriod was a pure bookkeeping snapshot
 * with no way to record it was actually paid: VAT_OUTPUT/VAT_INPUT kept
 * accumulating every quarter's activity with nothing ever netting them
 * down, and there was no way to know whether a period had been settled
 * at all.
 */
class VatReturnSadadPaymentTest extends TestCase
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

    /**
     * Q3 with 400 of its own recoverable input tax plus 100 brought
     * forward from Q2 (itself unconsumed input tax still sitting in
     * VAT_INPUT) against 1000 of output tax — 500 payable, matching the
     * exact numbers the wishlist's own worked example implies.
     */
    private function makePeriod(Company $company, User $owner, array $overrides = []): VatReturnPeriod
    {
        return $company->vatReturnPeriods()->create(array_merge([
            'created_by' => $owner->id, 'period_start' => '2026-07-01', 'period_end' => '2026-09-30',
            'output_tax' => 1000, 'input_tax_purchases' => 300, 'expense_tax' => 100, 'net_recoverable_input_tax' => 400,
            'credit_brought_forward' => 100, 'amount_payable' => 500, 'credit_carried_forward' => 0,
        ], $overrides));
    }

    public function test_netting_amount_is_this_periods_input_tax_plus_brought_forward_credit_capped_at_output_tax(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner);

        $this->assertSame(500.0, $period->nettingAmount());
        $this->assertSame(500.0, $period->remainingBalance());
    }

    public function test_a_credit_position_period_nets_only_up_to_its_own_output_tax(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        // 400 + 100 brought forward = 500 available input, but only 100
        // of output tax exists to offset against — the rest stays an
        // unconsumed debit balance in VAT_INPUT, carried forward again.
        $period = $this->makePeriod($company, $owner, [
            'output_tax' => 100, 'amount_payable' => 0, 'credit_carried_forward' => 400,
        ]);

        $this->assertSame(100.0, $period->nettingAmount());
        $this->assertSame(0.0, $period->remainingBalance());
    }

    public function test_recording_a_full_sadad_payment_posts_both_the_netting_and_payment_entries(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $response = $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 500, 'paid_at' => '2026-10-05', 'reference' => 'SADAD-12345',
        ]);

        $response->assertSessionDoesntHaveErrors();
        $this->assertSame(0.0, $period->fresh()->remainingBalance());

        $vatOutput = AccountMapping::resolve($company->id, 'VAT_OUTPUT');
        $vatInput = AccountMapping::resolve($company->id, 'VAT_INPUT');
        $bankGlAccount = $bank->fresh()->glAccount();

        $netting = JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_netting')->where('source_id', $period->id)->with('lines')->first();
        $this->assertNotNull($netting, 'The netting entry must be posted.');
        $this->assertEqualsWithDelta(500, (float) $netting->lines->where('account_id', $vatOutput->id)->sum('debit'), 0.01);
        $this->assertEqualsWithDelta(500, (float) $netting->lines->where('account_id', $vatInput->id)->sum('credit'), 0.01);

        $paymentEntry = JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_payment')->with('lines')->first();
        $this->assertNotNull($paymentEntry, 'The payment entry must be posted.');
        $this->assertEqualsWithDelta(500, (float) $paymentEntry->lines->where('account_id', $vatOutput->id)->sum('debit'), 0.01);
        $this->assertEqualsWithDelta(500, (float) $paymentEntry->lines->where('account_id', $bankGlAccount->id)->sum('credit'), 0.01);
    }

    public function test_a_period_can_be_settled_in_more_than_one_sadad_payment(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 300, 'paid_at' => '2026-10-05',
        ])->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(200.0, $period->fresh()->remainingBalance(), 0.01);

        // The netting entry must only ever be posted once, not once per
        // payment.
        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 200, 'paid_at' => '2026-10-20',
        ])->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(0.0, $period->fresh()->remainingBalance(), 0.01);
        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_netting')->where('source_id', $period->id)->count());
        $this->assertSame(2, JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_payment')->count());
        $this->assertCount(2, $period->fresh()->payments);
    }

    /**
     * "now net payable is coming 2925.59 but we have 3113.41... what
     * other software doing this type?" — QuickBooks/Xero/Zoho let a
     * payment exceed the period's own calculated figure and carry the
     * excess forward as a credit, rather than rejecting it outright.
     */
    public function test_a_payment_larger_than_the_remaining_balance_is_accepted_and_the_excess_carries_forward(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $response = $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 600, 'paid_at' => '2026-10-05',
        ]);

        $response->assertSessionDoesntHaveErrors();
        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_payment')->count());
        $this->assertEqualsWithDelta(600.0, $period->fresh()->totalPaid(), 0.01);
        // 600 paid against a 500 payable — 100 overpaid, tracked as this
        // period's own carried-forward cash credit, never touching
        // credit_carried_forward (the separate, input-tax-only chain).
        $this->assertEqualsWithDelta(100.0, $period->fresh()->overpaidAmount(), 0.01);
        $this->assertEqualsWithDelta(100.0, (float) $period->fresh()->cash_credit_carried_forward, 0.01);
        $this->assertEqualsWithDelta(0.0, (float) $period->fresh()->credit_carried_forward, 0.01);
    }

    /**
     * The cash credit from an overpaid period reduces the next period's
     * amount_payable dollar for dollar — separate from, and on top of,
     * the ordinary input-tax credit_brought_forward chain.
     */
    public function test_an_overpaid_periods_cash_credit_reduces_the_next_periods_amount_payable(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 600, 'paid_at' => '2026-10-05',
        ])->assertSessionDoesntHaveErrors();

        $createResponse = $this->actingAs($owner)->get(route('app.reports.vat-returns.create', ['custom' => 1, 'period_start' => '2026-10-01', 'period_end' => '2026-12-31']));
        $createResponse->assertOk();
        $createResponse->assertSee('value="100.00"', false);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.store'), [
            'period_start' => '2026-10-01', 'period_end' => '2026-12-31',
            'credit_brought_forward' => 0, 'cash_credit_available' => 100,
        ])->assertSessionDoesntHaveErrors();

        $q4 = VatReturnPeriod::where('company_id', $company->id)->where('id', '!=', $period->id)->latest('id')->firstOrFail();
        // Q4 has no sales/purchases recorded in this test, so its own
        // gross payable before the cash credit is 0 — the full 100
        // simply has nothing to offset yet and rolls forward again.
        $this->assertEqualsWithDelta(0.0, (float) $q4->amount_payable, 0.01);
        $this->assertEqualsWithDelta(100.0, (float) $q4->cash_credit_carried_forward, 0.01);
    }

    public function test_a_period_with_nothing_payable_refuses_a_sadad_payment(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner, ['output_tax' => 100, 'amount_payable' => 0, 'credit_carried_forward' => 400]);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $response = $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => $bank->id, 'amount' => 50, 'paid_at' => '2026-10-05',
        ]);

        $response->assertSessionHasErrors('amount');
        $this->assertSame(0, JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_netting')->count());
    }

    public function test_the_show_page_offers_the_sadad_payment_form_only_while_a_balance_remains(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $period = $this->makePeriod($company, $owner);
        BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        $this->actingAs($owner)->get(route('app.reports.vat-returns.show', $period))
            ->assertOk()->assertSee(__('Record SADAD Payment'));

        app(LedgerPostingService::class);
        $this->actingAs($owner)->post(route('app.reports.vat-returns.sadad-payment', $period), [
            'bank_account_id' => BankAccount::first()->id, 'amount' => 500, 'paid_at' => '2026-10-05',
        ]);

        $this->actingAs($owner)->get(route('app.reports.vat-returns.show', $period->fresh()))
            ->assertOk()->assertDontSee(__('Record SADAD Payment'));
    }
}
