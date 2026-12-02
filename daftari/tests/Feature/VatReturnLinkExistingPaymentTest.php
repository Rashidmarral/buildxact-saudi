<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\VatReturnPeriod;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "i have already recorded manual entry for vat that i have paid from
 * bank how can i link it" — a manual journal entry (debit VAT Output,
 * credit a specific bank account) recorded before discovering, or
 * instead of, the SADAD payment form must be claimable as that period's
 * own tracked payment rather than needing to be reversed and re-entered,
 * and without ever posting a second, duplicate payment entry.
 */
class VatReturnLinkExistingPaymentTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function makePeriod(Company $company, User $owner, array $overrides = []): VatReturnPeriod
    {
        return $company->vatReturnPeriods()->create(array_merge([
            'created_by' => $owner->id, 'period_start' => '2026-04-01', 'period_end' => '2026-06-30',
            'output_tax' => 3113.41, 'input_tax_purchases' => 187.82, 'expense_tax' => 0, 'net_recoverable_input_tax' => 187.82,
            'credit_brought_forward' => 0, 'amount_payable' => 2925.59, 'credit_carried_forward' => 0,
        ], $overrides));
    }

    private function makeManualVatPaymentEntry(Company $company, User $owner, BankAccount $bank, float $amount): JournalEntry
    {
        $vatOutput = AccountMapping::resolve($company->id, 'VAT_OUTPUT');
        $glAccount = $bank->glAccount();

        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => '2026-06-10',
            'description' => 'VAT Payment to ZATCA via SADAD',
            'lines' => [
                ['account_id' => $vatOutput->id, 'debit' => $amount, 'credit' => 0],
                ['account_id' => $glAccount->id, 'debit' => 0, 'credit' => $amount],
            ],
        ])->assertSessionDoesntHaveErrors();

        return JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->latest('id')->firstOrFail();
    }

    public function test_the_period_page_offers_the_manual_entry_as_a_linkable_payment(): void
    {
        [$company, $owner] = $this->makeOwner();
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Company Account', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $entry = $this->makeManualVatPaymentEntry($company, $owner, $bank, 3113.41);

        $response = $this->actingAs($owner)->get(route('app.reports.vat-returns.show', $period));

        $response->assertOk();
        $response->assertSee($entry->entry_number);
        $response->assertSee('Company Account');
    }

    public function test_linking_the_entry_claims_it_as_the_payment_without_a_new_gl_posting(): void
    {
        [$company, $owner] = $this->makeOwner();
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Company Account', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $entry = $this->makeManualVatPaymentEntry($company, $owner, $bank, 3113.41);

        $response = $this->actingAs($owner)->post(route('app.reports.vat-returns.link-payment', $period), [
            'journal_entry_id' => $entry->id,
        ]);

        $response->assertSessionDoesntHaveErrors();
        $period->refresh();

        // 3,113.41 paid against a 2,925.59 payable.
        $this->assertEqualsWithDelta(1, $period->payments->count(), 0.01);
        $this->assertEqualsWithDelta(3113.41, $period->totalPaid(), 0.01);
        $this->assertEqualsWithDelta(187.82, $period->overpaidAmount(), 0.01);
        $this->assertEqualsWithDelta(187.82, (float) $period->cash_credit_carried_forward, 0.01);

        // The existing entry is now this payment's own GL posting — no
        // second "vat_return_payment" entry was ever created.
        $entry->refresh();
        $this->assertSame('vat_return_payment', $entry->source_type);
        $this->assertSame($period->payments->first()->id, $entry->source_id);
        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_payment')->count());
        // The one-time netting entry was posted too.
        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'vat_return_netting')->where('source_id', $period->id)->count());
    }

    /**
     * "i have linked the payment here but it not reflect on vat return
     * filing page... still showing amount in payable" — the filings
     * list's "Amount payable" column always showed the frozen,
     * calculated figure with no regard to whether it had since been
     * paid, so a fully (or over-) paid period looked exactly like an
     * unpaid one. It still shows that same figure (it's the real,
     * on-file number), but now with a live status underneath it.
     */
    public function test_the_filings_list_shows_the_overpaid_status_not_just_the_static_payable_figure(): void
    {
        [$company, $owner] = $this->makeOwner();
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Company Account', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $entry = $this->makeManualVatPaymentEntry($company, $owner, $bank, 3113.41);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.link-payment', $period), [
            'journal_entry_id' => $entry->id,
        ])->assertSessionDoesntHaveErrors();

        $response = $this->actingAs($owner)->get(route('app.reports.vat-returns.index'));

        $response->assertOk();
        $response->assertSee(Money::format(2925.59));
        $response->assertSee('Overpaid by');
        $response->assertSee(Money::format(187.82));
        // "here must show... credit forward as well" — the overpayment
        // also has to show up in "Credit carried forward", not just as
        // a note under "Amount payable".
        $response->assertSee('From an overpaid SADAD payment');

        $showResponse = $this->actingAs($owner)->get(route('app.reports.vat-returns.show', $period));
        $showResponse->assertOk();
        $showResponse->assertSee('Overpaid by');
        $showResponse->assertSee('From an overpaid SADAD payment');
    }

    public function test_a_linked_entry_no_longer_offers_itself_or_reverses_as_a_plain_manual_entry(): void
    {
        [$company, $owner] = $this->makeOwner();
        $period = $this->makePeriod($company, $owner);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Company Account', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $entry = $this->makeManualVatPaymentEntry($company, $owner, $bank, 2925.59);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.link-payment', $period), [
            'journal_entry_id' => $entry->id,
        ])->assertSessionDoesntHaveErrors();

        $response = $this->actingAs($owner)->get(route('app.reports.vat-returns.show', $period));
        $response->assertOk();
        $response->assertDontSee(__('Or link a payment you already recorded as a manual entry'));

        $this->actingAs($owner)->post(route('app.journals.reverse', $entry))->assertForbidden();
    }

    public function test_an_unrelated_manual_entry_is_never_offered(): void
    {
        [$company, $owner] = $this->makeOwner();
        $period = $this->makePeriod($company, $owner);
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Company Account', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $glAccount = $bank->glAccount();

        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => '2026-06-10', 'description' => 'Owner capital injection',
            'lines' => [
                ['account_id' => $glAccount->id, 'debit' => 5000, 'credit' => 0],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 5000],
            ],
        ])->assertSessionDoesntHaveErrors();

        $response = $this->actingAs($owner)->get(route('app.reports.vat-returns.show', $period));

        $response->assertOk();
        $response->assertDontSee('Owner capital injection');
    }
}
