<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "the account ledger... gets progressively slower" — JournalController::
 * ledger() used to load every JournalEntryLine ever posted to the
 * selected account in one query with no date filter at all, exactly the
 * page a user lands on with nothing chosen yet. Defaulting to the
 * current fiscal year keeps that default view bounded; an explicit date
 * range (including one that reaches back before the company existed)
 * still works exactly as before.
 */
class AccountLedgerDefaultDateRangeTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndOwner(): array
    {
        $company = Company::create(['name' => 'Ledger Range Co.', 'slug' => 'ledgerrange-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_with_no_date_filter_only_the_current_fiscal_year_is_included_in_the_opening_balance(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->first();
        $capital = Account::where('company_id', $company->id)->where('code', '3000')->first();
        $ledger = app(LedgerPostingService::class);

        // Two fiscal years ago — must be folded into the opening balance,
        // not individually listed, once the default range kicks in.
        $ledger->post($company, 'manual', 9101, 'Old contribution', $company->fiscalYearStartFor(now())->subYears(2), [
            ['account_id' => $bank->id, 'debit' => 5000],
            ['account_id' => $capital->id, 'credit' => 5000],
        ]);
        // This fiscal year — must show as a line.
        $ledger->post($company, 'manual', 9102, 'This year contribution', now(), [
            ['account_id' => $bank->id, 'debit' => 1000],
            ['account_id' => $capital->id, 'credit' => 1000],
        ]);

        $response = $this->actingAs($owner)->get(route('app.ledger.index', ['account_id' => $bank->id]));

        $response->assertOk();
        $response->assertSee('This year contribution');
        $response->assertDontSee('Old contribution');
        // Folded into the opening balance rather than simply dropped.
        $response->assertSee(number_format(5000, 2));
        $response->assertSee(__('Showing the current fiscal year'), false);
    }

    public function test_an_explicit_from_date_reaching_back_before_the_default_still_shows_everything(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->first();
        $capital = Account::where('company_id', $company->id)->where('code', '3000')->first();
        $ledger = app(LedgerPostingService::class);

        $ledger->post($company, 'manual', 9103, 'Old contribution', $company->fiscalYearStartFor(now())->subYears(2), [
            ['account_id' => $bank->id, 'debit' => 5000],
            ['account_id' => $capital->id, 'credit' => 5000],
        ]);

        $response = $this->actingAs($owner)->get(route('app.ledger.index', [
            'account_id' => $bank->id, 'from' => '2000-01-01',
        ]));

        $response->assertOk();
        $response->assertSee('Old contribution');
        $response->assertDontSee(__('Showing the current fiscal year'), false);
    }

    public function test_the_view_full_history_link_is_only_shown_when_the_default_range_is_in_effect(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->first();

        $default = $this->actingAs($owner)->get(route('app.ledger.index', ['account_id' => $bank->id]));
        $default->assertSee(__('View full history'));

        $filtered = $this->actingAs($owner)->get(route('app.ledger.index', ['account_id' => $bank->id, 'from' => '2020-01-01']));
        $filtered->assertDontSee(__('View full history'));
    }
}
