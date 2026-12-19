<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * "FX revaluation... no scheduled auto-run" — making this run fully
 * unattended would need a live exchange-rate source (a real cost/
 * reliability decision), so instead: a monthly reminder once a company
 * actually has an open foreign-currency balance due for revaluation.
 */
class SendFxRevaluationRemindersTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndOwner(): array
    {
        $company = Company::create(['name' => 'FX Reminder Co.', 'slug' => 'fxremind-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        Role::seedSystemRoles($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_a_company_with_an_open_foreign_currency_invoice_is_notified(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'USD Client']);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-1',
            'issue_date' => now()->subDays(5), 'status' => 'sent', 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000, 'amount_paid' => 0,
        ]);

        Artisan::call('fx:send-revaluation-reminders');

        $this->assertSame(1, $owner->notifications()->count());
        $this->assertSame(now()->format('Y-m'), $company->fresh()->fx_revaluation_reminder_sent_for);
    }

    public function test_a_company_with_no_foreign_currency_activity_at_all_is_never_notified(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();

        Artisan::call('fx:send-revaluation-reminders');

        $this->assertSame(0, $owner->notifications()->count());
        $this->assertNull($company->fresh()->fx_revaluation_reminder_sent_for);
    }

    public function test_a_fully_paid_foreign_currency_invoice_is_not_treated_as_open(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'USD Client']);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-2',
            'issue_date' => now()->subDays(5), 'status' => 'sent', 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000, 'amount_paid' => 1000,
        ]);

        Artisan::call('fx:send-revaluation-reminders');

        $this->assertSame(0, $owner->notifications()->count());
    }

    public function test_running_it_twice_in_the_same_month_never_double_notifies(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'USD Client']);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-3',
            'issue_date' => now()->subDays(5), 'status' => 'sent', 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000, 'amount_paid' => 0,
        ]);

        Artisan::call('fx:send-revaluation-reminders');
        Artisan::call('fx:send-revaluation-reminders');

        $this->assertSame(1, $owner->notifications()->count());
    }

    public function test_a_new_open_balance_next_month_notifies_again(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $client = Client::create(['company_id' => $company->id, 'name' => 'USD Client']);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-4',
            'issue_date' => now()->subDays(5), 'status' => 'sent', 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000, 'amount_paid' => 0,
        ]);
        $company->update(['fx_revaluation_reminder_sent_for' => now()->subMonthNoOverflow()->format('Y-m')]);

        Artisan::call('fx:send-revaluation-reminders');

        $this->assertSame(1, $owner->notifications()->count());
    }

    public function test_only_users_with_accounting_access_are_notified(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $salesOnlyRole = \App\Models\Role::where('company_id', $company->id)->where('slug', 'sales')->firstOrFail();
        $salesUser = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $salesUser->roles()->attach($salesOnlyRole);

        $client = Client::create(['company_id' => $company->id, 'name' => 'USD Client']);
        Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-USD-5',
            'issue_date' => now()->subDays(5), 'status' => 'sent', 'currency' => 'USD', 'exchange_rate' => 3.75,
            'subtotal' => 1000, 'vat_total' => 0, 'total' => 1000, 'amount_paid' => 0,
        ]);

        Artisan::call('fx:send-revaluation-reminders');

        $this->assertSame(1, $owner->notifications()->count());
        $this->assertSame(0, $salesUser->notifications()->count());
    }
}
