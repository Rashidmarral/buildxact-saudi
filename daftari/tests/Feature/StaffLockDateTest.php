<?php

namespace Tests\Feature;

use App\Exceptions\PeriodLockedException;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Period locking with role-tiered override" — a second, independent lock
 * date (staff_lock_date) that blocks only a user without the 'settings'
 * permission, while a user who holds it (owner, or a custom role granted
 * Settings) can still post up until the real, always-enforced
 * accounting_lock_date. Mirrors Xero's Standard vs. Adviser lock dates.
 * The existing hard accounting_lock_date is untouched — it still blocks
 * absolutely everyone, including the owner (see AccountingPeriodLockTest).
 */
class StaffLockDateTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Staff Lock Co.', 'slug' => 'stafflock-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeStaffWithoutSettings(Company $company): User
    {
        $role = Role::create(['company_id' => $company->id, 'name' => 'Bookkeeper', 'slug' => 'bookkeeper', 'permissions' => ['accounting', 'cash_banks']]);
        $staff = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $staff->roles()->attach($role);

        return $staff;
    }

    public function test_a_staff_member_without_settings_permission_is_blocked_by_the_staff_lock(): void
    {
        $company = $this->makeCompany();
        $company->update(['staff_lock_date' => '2026-06-30']);
        $staff = $this->makeStaffWithoutSettings($company);

        $this->actingAs($staff);
        $expense = Expense::create([
            'company_id' => $company->id, 'gross_amount' => 115, 'amount' => 100, 'vat_amount' => 15,
            'tax_category' => 'standard_15', 'expense_date' => '2026-06-15', 'status' => 'approved',
        ]);

        $this->expectException(PeriodLockedException::class);
        app(LedgerPostingService::class)->postExpense($expense);
    }

    public function test_the_owner_can_still_post_past_the_staff_lock(): void
    {
        $company = $this->makeCompany();
        $company->update(['staff_lock_date' => '2026-06-30']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $this->actingAs($owner);
        $expense = Expense::create([
            'company_id' => $company->id, 'gross_amount' => 115, 'amount' => 100, 'vat_amount' => 15,
            'tax_category' => 'standard_15', 'expense_date' => '2026-06-15', 'status' => 'approved',
        ]);

        $entry = app(LedgerPostingService::class)->postExpense($expense);

        $this->assertNotNull($entry, 'The owner must still be able to post past the staff lock.');
    }

    public function test_a_custom_role_granted_settings_can_also_post_past_the_staff_lock(): void
    {
        $company = $this->makeCompany();
        $company->update(['staff_lock_date' => '2026-06-30']);
        $role = Role::create(['company_id' => $company->id, 'name' => 'Accountant Plus', 'slug' => 'accountant-plus', 'permissions' => ['accounting', 'settings']]);
        $accountant = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $accountant->roles()->attach($role);

        $this->actingAs($accountant);
        $expense = Expense::create([
            'company_id' => $company->id, 'gross_amount' => 115, 'amount' => 100, 'vat_amount' => 15,
            'tax_category' => 'standard_15', 'expense_date' => '2026-06-15', 'status' => 'approved',
        ]);

        $entry = app(LedgerPostingService::class)->postExpense($expense);

        $this->assertNotNull($entry);
    }

    public function test_the_hard_lock_still_blocks_everyone_including_a_settings_holder(): void
    {
        $company = $this->makeCompany();
        $company->update(['accounting_lock_date' => '2026-06-30']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $this->actingAs($owner);
        $expense = Expense::create([
            'company_id' => $company->id, 'gross_amount' => 115, 'amount' => 100, 'vat_amount' => 15,
            'tax_category' => 'standard_15', 'expense_date' => '2026-06-15', 'status' => 'approved',
        ]);

        $this->expectException(PeriodLockedException::class);
        app(LedgerPostingService::class)->postExpense($expense);
    }

    public function test_no_staff_lock_date_never_blocks_posting(): void
    {
        $company = $this->makeCompany();
        $staff = $this->makeStaffWithoutSettings($company);

        $this->actingAs($staff);
        $expense = Expense::create([
            'company_id' => $company->id, 'gross_amount' => 115, 'amount' => 100, 'vat_amount' => 15,
            'tax_category' => 'standard_15', 'expense_date' => '2020-01-01', 'status' => 'approved',
        ]);

        $entry = app(LedgerPostingService::class)->postExpense($expense);

        $this->assertNotNull($entry);
    }

    public function test_a_system_posting_with_no_signed_in_user_is_still_blocked_by_the_staff_lock(): void
    {
        $company = $this->makeCompany();
        $company->update(['staff_lock_date' => '2026-06-30']);

        $expense = Expense::create([
            'company_id' => $company->id, 'gross_amount' => 115, 'amount' => 100, 'vat_amount' => 15,
            'tax_category' => 'standard_15', 'expense_date' => '2026-06-15', 'status' => 'approved',
        ]);

        $this->expectException(PeriodLockedException::class);
        app(LedgerPostingService::class)->postExpense($expense);
    }

    public function test_owner_can_set_and_clear_the_staff_lock_date_from_settings(): void
    {
        $company = $this->makeCompany();
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $this->actingAs($owner)->post(route('app.settings.approvals.staff-lock-date'), [
            'staff_lock_date' => '2026-06-30',
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame('2026-06-30', $owner->company->fresh()->staff_lock_date->toDateString());
        $this->assertNotNull(AuditLog::where('action', 'company.staff_lock_date_update')->first());

        $this->actingAs($owner)->post(route('app.settings.approvals.staff-lock-date'), [
            'staff_lock_date' => '',
        ])->assertSessionDoesntHaveErrors();

        $this->assertNull($owner->company->fresh()->staff_lock_date);
    }

    public function test_a_staff_member_cannot_reach_the_staff_lock_date_settings_route(): void
    {
        $company = $this->makeCompany();
        $staff = $this->makeStaffWithoutSettings($company);

        $this->actingAs($staff)->post(route('app.settings.approvals.staff-lock-date'), [
            'staff_lock_date' => '2026-06-30',
        ])->assertForbidden();

        $this->assertNull($company->fresh()->staff_lock_date);
    }
}
