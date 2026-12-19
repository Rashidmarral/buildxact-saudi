<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Audit trail / immutable activity log on accounting records" — Chart of
 * Accounts edits (create/update/deactivate/activate/delete) and account
 * mapping changes used to leave no record at all, unlike every other
 * accounting action in the app (journal entries, expenses, vouchers, ...),
 * all of which already call AuditLog::record(). Repointing a mapping is
 * the highest-value one: it silently redirects where every future posting
 * of that kind lands company-wide with no record of who changed it or
 * from what, until now.
 */
class AccountControllerAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Audit Trail Co.', 'slug' => 'audittrail-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_creating_an_account_is_logged(): void
    {
        [, $owner] = $this->makeOwner();

        $this->actingAs($owner)->post(route('app.accounts.store'), [
            'code' => '1510', 'name' => 'Vehicles', 'type' => 'asset', 'normal_balance' => 'debit',
        ])->assertSessionDoesntHaveErrors();

        $this->assertNotNull(AuditLog::where('action', 'account.create')->first());
    }

    public function test_updating_an_account_is_logged_with_old_and_new_values(): void
    {
        [$company, $owner] = $this->makeOwner();
        $account = Account::where('company_id', $company->id)->where('code', '4000')->firstOrFail();

        $this->actingAs($owner)->put(route('app.accounts.update', $account), [
            'code' => '4000', 'name' => 'Renamed Revenue', 'type' => 'revenue', 'normal_balance' => 'credit',
        ])->assertSessionDoesntHaveErrors();

        $log = AuditLog::where('action', 'account.update')->first();
        $this->assertNotNull($log);
        $this->assertNotSame($log->old_value['name'], $log->new_value['name']);
        $this->assertSame('Renamed Revenue', $log->new_value['name']);
    }

    public function test_deactivating_and_activating_an_account_is_logged(): void
    {
        [$company, $owner] = $this->makeOwner();
        $account = Account::create(['company_id' => $company->id, 'code' => '1520', 'name' => 'Custom Asset', 'type' => 'asset', 'normal_balance' => 'debit']);

        $this->actingAs($owner)->post(route('app.accounts.deactivate', $account))->assertSessionDoesntHaveErrors();
        $this->assertNotNull(AuditLog::where('action', 'account.deactivate')->first());

        $this->actingAs($owner)->post(route('app.accounts.activate', $account))->assertSessionDoesntHaveErrors();
        $this->assertNotNull(AuditLog::where('action', 'account.activate')->first());
    }

    public function test_deleting_an_account_is_logged_even_though_the_subject_is_gone(): void
    {
        [$company, $owner] = $this->makeOwner();
        $account = Account::create(['company_id' => $company->id, 'code' => '1530', 'name' => 'Deletable Asset', 'type' => 'asset', 'normal_balance' => 'debit']);

        $this->actingAs($owner)->delete(route('app.accounts.destroy', $account))->assertSessionDoesntHaveErrors();

        $log = AuditLog::where('action', 'account.delete')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('1530', $log->description);
        $this->assertNull(Account::find($account->id));
    }

    public function test_repointing_an_account_mapping_is_logged_with_the_old_and_new_account(): void
    {
        [$company, $owner] = $this->makeOwner();
        $newCash = Account::create(['company_id' => $company->id, 'code' => '1005', 'name' => 'Petty Cash Box', 'type' => 'asset', 'normal_balance' => 'debit']);
        $oldMapping = AccountMapping::where('company_id', $company->id)->where('key', 'DEFAULT_CASH')->first();

        $this->actingAs($owner)->post(route('app.accounts.mappings.update'), [
            'key' => 'DEFAULT_CASH', 'account_id' => $newCash->id,
        ])->assertSessionDoesntHaveErrors();

        $log = AuditLog::where('action', 'account_mapping.update')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString($oldMapping->account->code, $log->description);
        $this->assertStringContainsString('1005', $log->description);
    }
}
