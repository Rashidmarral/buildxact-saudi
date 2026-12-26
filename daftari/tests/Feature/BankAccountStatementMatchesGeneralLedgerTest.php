<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\Project;
use App\Models\ReceiptVoucher;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\BankAccountLedgerService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "why banks report negative values in bank & cash menu for the same
 * accounts cash in hand, company account, snb operating account shows
 * accurate value in the trial balance or balance sheet" — the Account
 * Reports statement used to be rebuilt from six hardcoded document
 * types instead of the account's own general-ledger line, so a manual
 * journal entry (or payroll settlement, VAT payment, POS/card
 * settlement, cheque clearance — any posting outside those six types)
 * never showed up on it, letting its running balance silently drift
 * away from the Trial Balance / Balance Sheet / BankAccount::currentBalance().
 * Only applies once a bank account has its own dedicated GL line
 * (BankAccount::glAccount()) and no project filter narrows the view —
 * a project-scoped slice still has to be rebuilt per document, since GL
 * lines carry no project_id to filter by.
 */
class BankAccountStatementMatchesGeneralLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_a_manual_journal_entry_now_appears_on_the_accounts_statement(): void
    {
        [$company, $owner] = $this->makeOwner();
        $account = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 1000]);
        $glAccount = $account->glAccount();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();

        app(LedgerPostingService::class)->post($company, 'manual', 9001, 'Owner capital injection', now(), [
            ['account_id' => $glAccount->id, 'debit' => 5000],
            ['account_id' => $equity->id, 'credit' => 5000],
        ]);

        $response = $this->actingAs($owner)->get(route('app.account-reports.show', $account));

        $response->assertOk();
        // Opening 1000 + manual entry 5000 = 6000 — previously invisible
        // and the closing balance would have just stayed at 1000.
        $response->assertSee(Money::format(6000));
        $response->assertSee('Owner capital injection');
    }

    public function test_the_statement_never_disagrees_with_the_accounts_own_current_balance(): void
    {
        [$company, $owner] = $this->makeOwner();
        $account = BankAccount::create(['company_id' => $company->id, 'name' => 'Company Account', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 2000]);
        $glAccount = $account->glAccount();
        $expenseAccount = Account::where('company_id', $company->id)->where('code', '5000')->first()
            ?? Account::where('company_id', $company->id)->where('type', 'expense')->firstOrFail();

        $ledger = app(LedgerPostingService::class);
        $ledger->post($company, 'manual', 9101, 'Payroll settlement', now()->subDays(3), [
            ['account_id' => $expenseAccount->id, 'debit' => 1200],
            ['account_id' => $glAccount->id, 'credit' => 1200],
        ]);
        $ledger->post($company, 'manual', 9102, 'VAT SADAD payment', now()->subDay(), [
            ['account_id' => $expenseAccount->id, 'debit' => 300],
            ['account_id' => $glAccount->id, 'credit' => 300],
        ]);

        $response = $this->actingAs($owner)->get(route('app.account-reports.show', $account));

        $response->assertOk();
        $response->assertSee(Money::format($account->fresh()->currentBalance()));
    }

    public function test_a_from_date_filter_correctly_folds_earlier_activity_into_the_opening_balance(): void
    {
        [$company, $owner] = $this->makeOwner();
        $account = BankAccount::create(['company_id' => $company->id, 'name' => 'Cash in hand', 'type' => 'cash', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 500]);
        $glAccount = $account->glAccount();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();
        $ledger = app(LedgerPostingService::class);

        $ledger->post($company, 'manual', 9201, 'Old contribution', now()->subMonthsNoOverflow(2), [
            ['account_id' => $glAccount->id, 'debit' => 1000],
            ['account_id' => $equity->id, 'credit' => 1000],
        ]);
        $ledger->post($company, 'manual', 9202, 'Recent contribution', now(), [
            ['account_id' => $glAccount->id, 'debit' => 300],
            ['account_id' => $equity->id, 'credit' => 300],
        ]);

        $response = $this->actingAs($owner)->get(route('app.account-reports.show', [
            $account,
            'from' => now()->startOfMonth()->toDateString(),
        ]));

        $response->assertOk();
        // Opening balance folds in the 1000 from before the filter, plus
        // the original 500, leaving only the 300 as an in-period row.
        $response->assertSee(Money::format(1500));
        $response->assertSee(Money::format(1800));
        $response->assertDontSee('Old contribution');
        $response->assertSee('Recent contribution');
    }

    public function test_a_project_scoped_statement_still_uses_the_document_based_reconstruction(): void
    {
        // Regression guard: adding the GL-based path for the plain
        // account statement must never change the project-filtered
        // Project Cash Flow slice, which genuinely cannot be computed
        // from GL lines (no project_id on a JournalEntryLine) — exercised
        // directly against the shared service to avoid coupling this to
        // the separately-gated/paid Project Cash Flow module's own
        // permission and subscription setup.
        [$company] = $this->makeOwner();
        $account = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 1000]);
        $glAccount = $account->glAccount();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->firstOrFail();

        // A manual journal entry has no project_id at all, so it must
        // stay invisible to a project-scoped view (same as before this
        // fix) even though it now shows up on the account's own
        // unscoped statement.
        app(LedgerPostingService::class)->post($company, 'manual', 9301, 'Owner capital injection', now(), [
            ['account_id' => $glAccount->id, 'debit' => 5000],
            ['account_id' => $equity->id, 'credit' => 5000],
        ]);

        $project = Project::create(['company_id' => $company->id, 'code' => 'PROJ-9001', 'name' => 'Villa Build', 'status' => 'active']);
        $receipt = ReceiptVoucher::create([
            'company_id' => $company->id, 'bank_account_id' => $account->id, 'project_id' => $project->id, 'party_type' => 'customer',
            'voucher_number' => 'RV-9001', 'date' => now()->toDateString(), 'payer_name' => 'A Client',
            'amount' => 750, 'method' => 'bank_transfer', 'status' => 'issued',
        ]);

        // Project-scoped: bankAccountId given, but so is a projectId —
        // must stay on the old per-document reconstruction, which does
        // see this project-tagged receipt but can never see the GL-only
        // manual entry (it carries no project_id at all).
        $projectScoped = app(BankAccountLedgerService::class)->build(projectId: $project->id, bankAccountId: $account->id);
        $this->assertTrue($projectScoped['rows']->contains('id', 'receipt-'.$receipt->id));
        $this->assertFalse($projectScoped['rows']->contains(fn (array $row) => ($row['party'] ?? null) === 'Owner capital injection'));

        // Unscoped: bankAccountId alone — the new GL-based path, correctly
        // including the manual entry the per-document reconstruction
        // could never see.
        $unscoped = app(BankAccountLedgerService::class)->build(projectId: null, bankAccountId: $account->id);
        $this->assertTrue($unscoped['rows']->contains(fn (array $row) => ($row['party'] ?? null) === 'Owner capital injection'));
        $this->assertSame(6000.0, $unscoped['closing_balance']);
    }
}
