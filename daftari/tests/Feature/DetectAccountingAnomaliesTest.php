<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Notifications\GenericNotification;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * "Write a background script that flags suspicious transactions" — the
 * unattended half of CompanyAuditService's negative-balance/expense-
 * spike checks (CompanyAuditAnomalyChecksTest covers the checks
 * themselves; the Company Audit page already surfaces them live). An
 * owner who never opens that page still gets told, once a day while an
 * issue persists — same notify-once-then-wait-for-change shape as
 * CheckLowStock and the company-document expiry reminders.
 */
class DetectAccountingAnomaliesTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Anomaly Co.', 'slug' => 'anomaly-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Role::seedSystemRoles($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function overdrawBank(Company $company): void
    {
        $bank = Account::where('company_id', $company->id)->where('code', '1100')->firstOrFail();
        $expenseAccount = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();

        app(LedgerPostingService::class)->postManual($company, 'Paid from empty bank', now(), [
            ['account_id' => $expenseAccount->id, 'debit' => 5000],
            ['account_id' => $bank->id, 'credit' => 5000],
        ]);
    }

    public function test_an_overdrawn_account_notifies_audit_permitted_users_once(): void
    {
        Notification::fake();
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $this->overdrawBank($company);

        Artisan::call('audit:detect-anomalies');

        Notification::assertSentTo($owner, GenericNotification::class, fn (GenericNotification $n) => str_contains($n->title, '1 issue'));
        $this->assertTrue($company->fresh()->last_anomaly_alert_sent_at->isToday());

        Artisan::call('audit:detect-anomalies');
        Notification::assertSentToTimes($owner, GenericNotification::class, 1);
    }

    public function test_a_clean_company_is_never_notified(): void
    {
        Notification::fake();
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        Artisan::call('audit:detect-anomalies');

        Notification::assertNothingSentTo($owner);
        $this->assertNull($company->fresh()->last_anomaly_alert_sent_at);
    }

    public function test_only_users_with_the_audit_permission_are_notified(): void
    {
        Notification::fake();
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $role = Role::create(['company_id' => $company->id, 'name' => 'No Audit', 'slug' => 'no-audit-'.uniqid(), 'is_system' => false, 'permissions' => ['dashboard']]);
        $staff = User::factory()->create(['role' => 'staff', 'company_id' => $company->id, 'status' => 'active']);
        $staff->roles()->attach($role->id);
        $this->overdrawBank($company);

        Artisan::call('audit:detect-anomalies');

        Notification::assertSentTo($owner, GenericNotification::class);
        Notification::assertNothingSentTo($staff);
    }

    public function test_resending_the_same_day_does_not_duplicate_even_if_the_issue_count_changes(): void
    {
        Notification::fake();
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $this->overdrawBank($company);
        Artisan::call('audit:detect-anomalies');

        // A second, unrelated anomaly shows up later the same day — still
        // only one notification per day, so as not to spam on every run.
        $sales = Account::where('company_id', $company->id)->where('code', '4000')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        app(LedgerPostingService::class)->postManual($company, 'Miscoded reversal', now(), [
            ['account_id' => $sales->id, 'debit' => 1000],
            ['account_id' => $cash->id, 'credit' => 1000],
        ]);

        Artisan::call('audit:detect-anomalies');

        Notification::assertSentToTimes($owner, GenericNotification::class, 1);
    }

    public function test_the_guard_clearing_the_next_day_allows_a_fresh_notification(): void
    {
        Notification::fake();
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $this->overdrawBank($company);
        $company->update(['last_anomaly_alert_sent_at' => now()->subDay()]);

        Artisan::call('audit:detect-anomalies');

        Notification::assertSentToTimes($owner, GenericNotification::class, 1);
        $this->assertTrue($company->fresh()->last_anomaly_alert_sent_at->isToday());
    }
}
