<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\Reports\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "why it's showing only one account" — every real bank/cash account gets
 * its own dedicated ledger line under the generic 1000/1100 parents
 * (BankAccount::glAccount()), and nothing ever posts to those two parent
 * codes directly. cashFlow() used to hardcode exactly ['1000', '1100'] as
 * "all of cash", so its opening/closing cash and the whole operating
 * section's working-capital exclusion list only ever saw those two
 * near-always-empty parents — every actual bank account's real balance
 * was invisible to it. Fixed by keying off Account::category
 * ("Cash and cash equivalents"), which BankAccount::glAccount() now sets
 * on the sub-account it creates (and a migration backfilled onto every
 * one that already existed).
 */
class CashFlowIncludesAllBankAccountsTest extends TestCase
{
    use RefreshDatabase;

    private function postEntry(Company $company, string $date, array $lines): void
    {
        $entry = JournalEntry::create([
            'company_id' => $company->id, 'entry_number' => 'JE-'.uniqid(), 'entry_date' => $date,
            'source_type' => 'manual', 'description' => 'test',
        ]);

        foreach ($lines as [$accountId, $debit, $credit]) {
            JournalEntryLine::create(['journal_entry_id' => $entry->id, 'account_id' => $accountId, 'debit' => $debit, 'credit' => $credit]);
        }
    }

    public function test_the_cash_flow_report_includes_every_bank_accounts_own_ledger_line(): void
    {
        $company = Company::create(['name' => 'Multi-Bank Co.', 'slug' => 'multibank-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        $snb = BankAccount::create(['company_id' => $company->id, 'name' => 'SNB Operating', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $cash = BankAccount::create(['company_id' => $company->id, 'name' => 'Cash in hand', 'type' => 'cash', 'currency' => 'SAR', 'is_active' => true]);
        $snbGl = $snb->glAccount();
        $cashGl = $cash->glAccount();
        $revenue = Account::where('company_id', $company->id)->where('code', '4000')->firstOrFail();

        $this->assertNotSame('1100', $snbGl->code, 'Precondition: the bank account must get its own code, not the generic parent.');
        $this->assertSame('Cash and cash equivalents', $snbGl->category);
        $this->assertSame('Cash and cash equivalents', $cashGl->category);

        $this->postEntry($company, '2026-01-05', [[$snbGl->id, 50000, 0], [$revenue->id, 0, 50000]]);
        $this->postEntry($company, '2026-01-06', [[$cashGl->id, 7300, 0], [$revenue->id, 0, 7300]]);

        $result = app(FinancialReportService::class)->cashFlow($company, now()->startOfYear(), now()->endOfYear());

        $this->assertEqualsWithDelta(57300.0, $result['actualClosingCash'], 0.01);
        $this->assertTrue($result['reconciled']);
    }

    public function test_a_custom_fixed_asset_account_is_excluded_from_working_capital_not_counted_as_a_swing(): void
    {
        $company = Company::create(['name' => 'Custom Asset Co.', 'slug' => 'customasset-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        $customFixedAssetAccount = Account::create(['company_id' => $company->id, 'code' => '1510', 'name' => 'Vehicles (Custom)', 'type' => 'asset', 'normal_balance' => 'debit']);
        $cashGl = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        $this->postEntry($company, '2026-01-10', [[$customFixedAssetAccount->id, 20000, 0], [$cashGl->id, 0, 20000]]);
        FixedAsset::create([
            'company_id' => $company->id, 'account_id' => $customFixedAssetAccount->id, 'name' => 'Truck',
            'acquisition_date' => '2026-01-10', 'acquisition_cost' => 20000, 'useful_life_years' => 5,
        ]);

        $result = app(FinancialReportService::class)->cashFlow($company, now()->startOfYear(), now()->endOfYear());

        $this->assertTrue($result['workingCapitalLines']->where('account.code', '1510')->isEmpty(), 'A custom fixed-asset account must never appear as a working-capital swing.');
    }

    public function test_depreciation_posted_to_a_remapped_account_is_still_added_back(): void
    {
        $company = Company::create(['name' => 'Remapped Depreciation Co.', 'slug' => 'remapdep-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        $customDepreciationAccount = Account::create(['company_id' => $company->id, 'code' => '5151', 'name' => 'Depreciation (Custom)', 'type' => 'expense', 'normal_balance' => 'debit']);
        AccountMapping::updateOrCreate(['company_id' => $company->id, 'key' => 'DEPRECIATION_EXPENSE_DEFAULT'], ['account_id' => $customDepreciationAccount->id]);
        $accumulated = Account::where('company_id', $company->id)->where('code', '1550')->firstOrFail();

        $this->postEntry($company, '2026-01-15', [[$customDepreciationAccount->id, 500, 0], [$accumulated->id, 0, 500]]);

        $result = app(FinancialReportService::class)->cashFlow($company, now()->startOfYear(), now()->endOfYear());

        $this->assertEqualsWithDelta(500.0, $result['depreciation'], 0.01);
    }
}
