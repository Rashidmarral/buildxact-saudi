<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The 2026_12_10_010000 migration backfills accounts.category/parent_account_id
 * for every bank-account sub-ledger a pre-existing BankAccount::glAccount()
 * created with no category set. Its up() used
 * DB::table('accounts')->whereKey($id) to look a parent account up by id —
 * but whereKey() only exists on Eloquent\Builder, not on the plain
 * Query\Builder DB::table() returns. There, an unknown method starting with
 * "where" falls through to Builder::__call()'s dynamicWhere() resolver,
 * which parsed "whereKey" into where('key', ...) — and accounts has no
 * `key` column at all, so this failed outright on any company with an
 * existing bank-account sub-ledger: "Unknown column 'key' in 'WHERE'",
 * breaking every production deploy that had to run this migration against
 * real data. A fresh test database never has such a row before this
 * migration runs, so the full suite's usual RefreshDatabase runs never
 * exercised the failing branch — this test simulates that pre-existing
 * state directly, the same way BackfillItemsMissingBaseUnitMigrationTest
 * does for its own one-time catch-up migration.
 */
class BackfillBankAccountLedgerCategoriesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Backfill Co.', 'slug' => 'backfill-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    public function test_the_migration_backfills_category_and_parent_for_an_existing_bank_sub_account(): void
    {
        $company = $this->makeCompany();
        $defaultBank = AccountMapping::resolve($company->id, 'DEFAULT_BANK');

        $subAccount = Account::create([
            'company_id' => $company->id, 'code' => '1104', 'name' => 'Main Bank',
            'type' => $defaultBank->type, 'normal_balance' => $defaultBank->normal_balance,
            'category' => null, 'parent_account_id' => null,
        ]);
        $bankAccount = BankAccount::create([
            'company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank',
            'currency' => 'SAR', 'is_active' => true, 'account_id' => $subAccount->id,
        ]);

        $migration = require database_path('migrations/2026_12_10_010000_backfill_bank_account_ledger_categories.php');
        $migration->up();

        $subAccount->refresh();
        $this->assertSame($defaultBank->category, $subAccount->category);
        $this->assertSame($defaultBank->id, $subAccount->parent_account_id);
    }

    public function test_the_migration_resolves_cash_vs_bank_by_the_bank_accounts_own_type(): void
    {
        $company = $this->makeCompany();
        $defaultCash = AccountMapping::resolve($company->id, 'DEFAULT_CASH');

        $subAccount = Account::create([
            'company_id' => $company->id, 'code' => '1004', 'name' => 'Petty Cash',
            'type' => $defaultCash->type, 'normal_balance' => $defaultCash->normal_balance,
            'category' => null,
        ]);
        BankAccount::create([
            'company_id' => $company->id, 'name' => 'Petty Cash', 'type' => 'cash',
            'currency' => 'SAR', 'is_active' => true, 'account_id' => $subAccount->id,
        ]);

        $migration = require database_path('migrations/2026_12_10_010000_backfill_bank_account_ledger_categories.php');
        $migration->up();

        $this->assertSame($defaultCash->category, $subAccount->refresh()->category);
    }

    public function test_the_migration_never_overwrites_a_category_the_row_already_has(): void
    {
        $company = $this->makeCompany();

        $subAccount = Account::create([
            'company_id' => $company->id, 'code' => '1104', 'name' => 'Main Bank',
            'type' => 'asset', 'normal_balance' => 'debit', 'category' => 'Hand-corrected category',
        ]);
        BankAccount::create([
            'company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank',
            'currency' => 'SAR', 'is_active' => true, 'account_id' => $subAccount->id,
        ]);

        $migration = require database_path('migrations/2026_12_10_010000_backfill_bank_account_ledger_categories.php');
        $migration->up();

        $this->assertSame('Hand-corrected category', $subAccount->refresh()->category);
    }
}
