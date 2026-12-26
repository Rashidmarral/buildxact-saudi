<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\VatReturnPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Recording a VAT return period as filed did not protect it: a document
 * with VAT could still be dated inside it, silently changing the figures
 * the filed return was built from. The company now chooses to be warned
 * (default) or blocked, and can lock the books at the moment of filing.
 */
class FiledVatPeriodGuardTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(array $extra = []): Company
    {
        $company = Company::create(array_merge(['name' => 'Vat Guard Co.', 'slug' => 'vg-'.uniqid(), 'status' => 'active', 'currency' => 'SAR'], $extra));
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $plan = Plan::create([
            'name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000,
            'is_active' => true, 'has_vat_return_report' => true,
        ]);
        Subscription::create([
            'company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addYear(),
        ]);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function file(Company $company): VatReturnPeriod
    {
        return VatReturnPeriod::create([
            'company_id' => $company->id,
            'period_start' => now()->subMonths(2)->startOfMonth(),
            'period_end' => now()->subMonths(2)->endOfMonth(),
            'output_tax' => 0, 'input_tax_purchases' => 0, 'expense_tax' => 0, 'import_vat' => 0, 'reverse_charge_vat' => 0,
            'boxes' => [], 'net_recoverable_input_tax' => 0, 'credit_brought_forward' => 0, 'amount_payable' => 0,
            'credit_carried_forward' => 0, 'cash_credit_brought_forward' => 0, 'cash_credit_carried_forward' => 0,
        ]);
    }

    private function journal(User $owner, Company $company, string $date, string $vatCode = '2100'): \Illuminate\Testing\TestResponse
    {
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $vat = Account::where('company_id', $company->id)->where('code', $vatCode)->first();

        return $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => $date, 'description' => 'VAT adjustment',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 15, 'credit' => 0],
                ['account_id' => $vat->id, 'debit' => 0, 'credit' => 15],
            ],
        ]);
    }

    private function inFiledPeriod(): string
    {
        return now()->subMonths(2)->startOfMonth()->addDays(9)->toDateString();
    }

    public function test_by_default_an_entry_with_vat_in_a_filed_period_is_posted_with_a_warning(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $this->file($company);

        $this->journal($owner, $company, $this->inFiledPeriod())->assertSessionHas('warning');

        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
    }

    public function test_block_mode_refuses_it_and_posts_nothing(): void
    {
        $company = $this->makeCompany(['vat_filed_period_policy' => 'block']);
        $owner = $this->makeOwner($company);
        $this->file($company);

        $this->journal($owner, $company, $this->inFiledPeriod())->assertSessionHasErrors('entry_date');

        $this->assertSame(0, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
    }

    public function test_off_mode_ignores_filed_periods(): void
    {
        $company = $this->makeCompany(['vat_filed_period_policy' => 'off']);
        $owner = $this->makeOwner($company);
        $this->file($company);

        $this->journal($owner, $company, $this->inFiledPeriod())->assertSessionMissing('warning')->assertSessionDoesntHaveErrors();

        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
    }

    public function test_an_entry_dated_after_the_filed_period_is_untouched(): void
    {
        $company = $this->makeCompany(['vat_filed_period_policy' => 'block']);
        $owner = $this->makeOwner($company);
        $this->file($company);

        $this->journal($owner, $company, now()->toDateString())->assertSessionDoesntHaveErrors()->assertSessionMissing('warning');

        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
    }

    public function test_an_entry_that_does_not_touch_a_vat_account_is_untouched(): void
    {
        $company = $this->makeCompany(['vat_filed_period_policy' => 'block']);
        $owner = $this->makeOwner($company);
        $this->file($company);

        // Equity, not a VAT account.
        $this->journal($owner, $company, $this->inFiledPeriod(), '3000')->assertSessionDoesntHaveErrors();

        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
    }

    public function test_another_companys_filed_period_never_applies(): void
    {
        $company = $this->makeCompany(['vat_filed_period_policy' => 'block']);
        $owner = $this->makeOwner($company);
        $other = $this->makeCompany();
        $this->file($other);

        $this->journal($owner, $company, $this->inFiledPeriod())->assertSessionDoesntHaveErrors();

        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
    }

    public function test_filing_with_the_lock_option_locks_the_books_through_the_period_end(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $end = now()->subMonths(2)->endOfMonth();
        $this->actingAs($owner)->post(route('app.reports.vat-returns.store'), [
            'period_start' => now()->subMonths(2)->startOfMonth()->toDateString(),
            'period_end' => $end->toDateString(),
            'credit_brought_forward' => 0,
            'lock_books' => 1,
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame($end->toDateString(), $company->fresh()->accounting_lock_date->toDateString());
    }

    public function test_filing_without_the_option_leaves_the_lock_alone_and_never_moves_it_backwards(): void
    {
        $company = $this->makeCompany(['accounting_lock_date' => now()->toDateString()]);
        $owner = $this->makeOwner($company);

        $this->actingAs($owner)->post(route('app.reports.vat-returns.store'), [
            'period_start' => now()->subMonths(2)->startOfMonth()->toDateString(),
            'period_end' => now()->subMonths(2)->endOfMonth()->toDateString(),
            'credit_brought_forward' => 0,
            'lock_books' => 1,
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame(now()->toDateString(), $company->fresh()->accounting_lock_date->toDateString());
    }

    public function test_the_policy_can_be_changed_in_settings(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $this->actingAs($owner)->get(route('app.settings.index'))->assertOk()->assertSee('vat_filed_period_policy');

        $this->actingAs($owner)->put(route('app.settings.update'), [
            'name' => $company->name, 'invoice_prefix' => 'INV-', 'primary_customer_type' => 'mixed',
            'negative_number_format' => 'minus', 'rounding_mode' => 'half_up', 'vat_filed_period_policy' => 'block',
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame('block', $company->fresh()->vat_filed_period_policy);
    }
}
