<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Reports\FinancialReportService;
use Database\Seeders\NegativeJournalEntryLineNormalizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Re-verification of the Owner's Drawings contra-equity fix, against
 * the user's own exact report: "when we record Debit: Owner's Drawings /
 * Credit: Bank, the Balance Sheet adds the drawings to Total Equity
 * instead of subtracting it... a 5,000 withdrawal creates a 10,000
 * difference" (5,000 added instead of subtracted = a 10,000 swing).
 *
 * Covers the four things explicitly asked for:
 *  1. Database Schema & Account Type — Account::is_contra, persisted and
 *     auto-maintained (never user-set), is true for Owner's Drawings.
 *  2. Balance Sheet Query Logic — Total Equity nets contra-equity
 *     accounts instead of adding them, in every rendering path
 *     (FinancialReportService's own totals, the plain HTML view's
 *     inline category/section subtotals — a second, separate bug found
 *     and fixed during this re-verification — and the two-sided views).
 *  3. Report Display — Owner's Drawings shows as a literal negative
 *     number on the Balance Sheet and the Statement of Changes in
 *     Equity, not an absolute value with a Dr/Cr suffix.
 *  4. Existing Data — NegativeJournalEntryLineNormalizationSeeder
 *     normalizes any pre-existing negative-debit/-credit workaround row.
 *
 * Trial Balance needed no fix at all: it was already correct — see
 * test_the_trial_balance_was_already_correct_and_needed_no_fix below for
 * why (gross Dr/Cr columns, never netted, so a contra account's balance
 * already lands in the right column on its own).
 */
class OwnersDrawingsContraEquityReverificationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndOwner(): array
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function postContributionAndDrawing(Company $company, float $contribution, float $drawing): void
    {
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        $drawings = Account::where('company_id', $company->id)->where('code', '3100')->firstOrFail();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();
        $ledger = app(LedgerPostingService::class);

        // The start of the current month, not a fixed "10 days ago" —
        // the Statement of Changes in Equity test below reports from
        // now()->startOfMonth() through today, and subDays(10) landed in
        // the PREVIOUS month (silently moving this contribution into
        // "opening balance" instead of "this period's movement") on
        // every run during the first 10 days of a month. The 1st of this
        // month is always within [startOfMonth(), today], whichever day
        // today happens to be.
        $ledger->postManual($company, 'Capital contribution', now()->startOfMonth(), [
            ['account_id' => $bank->id, 'debit' => $contribution],
            ['account_id' => $equity->id, 'credit' => $contribution],
        ]);
        $ledger->postManual($company, 'Owner drawing', now(), [
            ['account_id' => $drawings->id, 'debit' => $drawing],
            ['account_id' => $bank->id, 'credit' => $drawing],
        ]);
    }

    public function test_owners_drawings_is_explicitly_flagged_as_contra_in_the_database(): void
    {
        [$company] = $this->makeCompanyAndOwner();
        $drawings = Account::where('company_id', $company->id)->where('code', '3100')->firstOrFail();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();

        $this->assertSame('equity', $drawings->type);
        $this->assertSame('debit', $drawings->normal_balance);
        $this->assertTrue($drawings->is_contra, "Owner's Drawings must be explicitly flagged is_contra.");
        $this->assertFalse($equity->is_contra, "The ordinary Owner's Equity account must not be flagged contra.");
    }

    public function test_is_contra_is_auto_maintained_and_cannot_be_set_by_mass_assignment(): void
    {
        [$company] = $this->makeCompanyAndOwner();

        // A brand new custom equity account with an ordinary (credit)
        // normal_balance must never be flagged contra, even if someone
        // tries to force it in — is_contra isn't in $fillable at all.
        $custom = Account::create([
            'company_id' => $company->id, 'code' => '3200', 'name' => 'Reserves', 'type' => 'equity',
            'normal_balance' => 'credit', 'is_contra' => true,
        ]);
        $this->assertFalse($custom->fresh()->is_contra);

        // Flip its normal_balance to debit (making it a genuine
        // contra-equity account) — the flag follows automatically on
        // the very next save, with nothing else changed.
        $custom->update(['normal_balance' => 'debit']);
        $this->assertTrue($custom->fresh()->is_contra);
    }

    public function test_the_balance_sheet_totals_correctly_net_a_5000_drawing_against_a_50000_contribution(): void
    {
        [$company] = $this->makeCompanyAndOwner();
        $this->postContributionAndDrawing($company, 50000, 5000);

        $bs = app(FinancialReportService::class)->balanceSheet($company, now());

        $this->assertEqualsWithDelta(45000.0, $bs['totalAssets'], 0.01);
        $this->assertEqualsWithDelta(45000.0, $bs['totalEquity'], 0.01);
        $this->assertTrue($bs['balanced'], 'A drawing must never throw the balance sheet out of balance.');
    }

    /**
     * The second bug found during this re-verification: the plain
     * Balance Sheet HTML page computes its own "Total of :category"/
     * "Total of :section" rows directly in the blade template
     * (independently of FinancialReportService::balanceSheet()'s own,
     * already-correct grand totals) — it was still summing the raw,
     * un-netted 'balance' field, so the page's own Capital section
     * subtotal disagreed with the correct "balanced" banner above it.
     */
    public function test_the_plain_balance_sheet_pages_own_capital_subtotal_is_also_netted(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $this->postContributionAndDrawing($company, 50000, 5000);

        $response = $this->actingAs($owner)->get(route('app.reports.balance-sheet'));

        $response->assertOk();
        $response->assertSee(number_format(45000, 2));
        $response->assertDontSee(number_format(55000, 2));
    }

    public function test_owners_drawings_displays_as_a_literal_negative_number_on_the_balance_sheet(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $this->postContributionAndDrawing($company, 50000, 5000);

        $this->actingAs($owner)->get(route('app.reports.balance-sheet'))
            ->assertOk()
            ->assertSee('-'.number_format(5000, 2), false);

        $this->actingAs($owner)->get(route('app.reports.balance-sheet-detailed'))
            ->assertOk()
            ->assertSee('-'.number_format(5000, 2), false);
    }

    public function test_the_statement_of_changes_in_equity_nets_the_drawing_and_shows_it_as_negative(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $this->postContributionAndDrawing($company, 50000, 5000);

        $scie = app(FinancialReportService::class)->statementOfChangesInEquity($company, now()->startOfMonth(), now()->endOfDay());

        $this->assertEqualsWithDelta(45000.0, $scie['totalMovement'], 0.01);
        $this->assertEqualsWithDelta(45000.0, $scie['totalClosing'], 0.01);
        $drawingsRow = $scie['rows']->first(fn ($r) => $r['account']->code === '3100');
        $this->assertEqualsWithDelta(-5000.0, $drawingsRow['movement'], 0.01);
        $this->assertEqualsWithDelta(-5000.0, $drawingsRow['closing'], 0.01);

        $this->actingAs($owner)->get(route('app.reports.statement-of-changes-in-equity'))
            ->assertOk()
            ->assertSee('-'.number_format(5000, 2), false)
            ->assertSee(number_format(45000, 2));
    }

    /**
     * Trial Balance was already correct and needed no change: it shows
     * gross opening/closing debit and credit columns side by side per
     * account (Account::drCrSuffix()'s own sibling, signedBalanceToDrCr())
     * rather than a single netted figure per category, so Owner's
     * Drawings' debit balance already lands in the Debit column next to
     * Owner's Equity's credit balance in the Credit column — nothing is
     * ever added together across the two sides in a way a contra account
     * could throw off.
     */
    public function test_the_trial_balance_was_already_correct_and_needed_no_fix(): void
    {
        [$company] = $this->makeCompanyAndOwner();
        $this->postContributionAndDrawing($company, 50000, 5000);

        $tb = app(FinancialReportService::class)->trialBalanceGrouped($company, now()->startOfMonth(), now()->endOfDay());

        $equityType = $tb['types']['equity'];
        $this->assertEqualsWithDelta(5000.0, $equityType['closingDebit'], 0.01);
        $this->assertEqualsWithDelta(50000.0, $equityType['closingCredit'], 0.01);
        $this->assertEqualsWithDelta(50000.0, $tb['grand']['closingDebit'], 0.01);
        $this->assertEqualsWithDelta(50000.0, $tb['grand']['closingCredit'], 0.01);
    }

    public function test_a_legacy_negative_debit_workaround_row_is_normalized_to_a_positive_credit(): void
    {
        [$company] = $this->makeCompanyAndOwner();
        $drawings = Account::where('company_id', $company->id)->where('code', '3100')->firstOrFail();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();

        // Simulates a pre-existing row entered as a workaround: a
        // negative debit on Drawings instead of a positive credit —
        // bypassing the application layer entirely (direct Eloquent
        // writes), the same way stale legacy data would already be on
        // file before this fix existed.
        $entry = app(LedgerPostingService::class)->postManual($company, 'Legacy drawing reversal', now(), [
            ['account_id' => $drawings->id, 'debit' => 1],
            ['account_id' => $bank->id, 'credit' => 1],
        ]);
        $line = $entry->lines()->where('account_id', $drawings->id)->firstOrFail();
        $line->forceFill(['debit' => -5000])->save();
        $bankLine = $entry->lines()->where('account_id', $bank->id)->firstOrFail();
        $bankLine->forceFill(['credit' => -5000])->save();

        (new NegativeJournalEntryLineNormalizationSeeder)->run();

        $this->assertSame(0.0, (float) $line->fresh()->debit);
        $this->assertSame(5000.0, (float) $line->fresh()->credit);
        $this->assertSame(0.0, (float) $bankLine->fresh()->credit);
        $this->assertSame(5000.0, (float) $bankLine->fresh()->debit);
        $this->assertSame(0, JournalEntryLine::where('debit', '<', 0)->orWhere('credit', '<', 0)->count());
    }

    public function test_reseeding_the_normalization_is_a_no_op(): void
    {
        [$company] = $this->makeCompanyAndOwner();
        $this->postContributionAndDrawing($company, 50000, 5000);

        (new NegativeJournalEntryLineNormalizationSeeder)->run();
        (new NegativeJournalEntryLineNormalizationSeeder)->run();

        $bs = app(FinancialReportService::class)->balanceSheet($company, now());
        $this->assertEqualsWithDelta(45000.0, $bs['totalAssets'], 0.01);
    }
}
