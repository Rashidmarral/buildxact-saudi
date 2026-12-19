<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\JournalEntry;
use App\Models\RecurringJournalEntry;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Same gap as ManualJournalEntryCostCenterTest, one table over: a
 * Recurring Journal Entry's template line had no cost_center_id column
 * at all, so a repeating posting (monthly depreciation, accruals) could
 * never be tagged to a cost centre even after Manual Journal Entry got
 * the same capability. generateEntry() already posts through
 * LedgerPostingService::postManual(), so wiring the template line's
 * cost_center_id into the lines array it builds is enough to carry it
 * all the way to the posted JournalEntryLine.
 */
class RecurringJournalEntryCostCenterTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Recurring JE CC Co.', 'slug' => 'recurring-je-cc-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        Role::seedSystemRoles($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_a_recurring_entry_line_can_be_tagged_to_a_cost_centre(): void
    {
        [$company, $owner] = $this->makeOwner();
        $costCenter = CostCenter::create(['company_id' => $company->id, 'name' => 'Sada Al Jeul', 'code' => 'CC-1', 'is_active' => true]);
        $expense = Account::where('company_id', $company->id)->where('code', '5100')->first();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();

        $this->actingAs($owner)->post(route('app.recurring-journal-entries.store'), [
            'title' => 'Monthly rent accrual',
            'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'lines' => [
                ['account_id' => $expense->id, 'debit' => 500, 'credit' => 0, 'cost_center_id' => $costCenter->id],
                ['account_id' => $cash->id, 'debit' => 0, 'credit' => 500],
            ],
        ])->assertSessionDoesntHaveErrors();

        $recurring = RecurringJournalEntry::where('company_id', $company->id)->first();
        $taggedLine = $recurring->lines()->where('account_id', $expense->id)->first();
        $this->assertSame($costCenter->id, $taggedLine->cost_center_id);
    }

    public function test_the_cost_centre_tag_carries_through_to_the_generated_posting(): void
    {
        [$company, $owner] = $this->makeOwner();
        $costCenter = CostCenter::create(['company_id' => $company->id, 'name' => 'Sada Al Jeul', 'code' => 'CC-1', 'is_active' => true]);
        $expense = Account::where('company_id', $company->id)->where('code', '5100')->first();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();

        $recurring = RecurringJournalEntry::create([
            'company_id' => $company->id, 'title' => 'Monthly rent accrual', 'frequency' => 'monthly',
            'start_date' => now()->toDateString(), 'next_run_date' => now()->toDateString(), 'status' => 'active',
        ]);
        $recurring->lines()->createMany([
            ['account_id' => $expense->id, 'debit' => 500, 'credit' => 0, 'cost_center_id' => $costCenter->id],
            ['account_id' => $cash->id, 'debit' => 0, 'credit' => 500],
        ]);

        Artisan::call('journals:generate-recurring');

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->first();
        $this->assertNotNull($entry);
        $taggedLine = $entry->lines()->where('account_id', $expense->id)->first();
        $this->assertSame($costCenter->id, $taggedLine->cost_center_id);
    }

    public function test_the_form_shows_a_cost_centre_column_only_when_cost_centres_exist(): void
    {
        [$company, $owner] = $this->makeOwner();

        $this->actingAs($owner)->get(route('app.recurring-journal-entries.create'))
            ->assertOk()->assertDontSee(__('Cost centre'));

        CostCenter::create(['company_id' => $company->id, 'name' => 'Sada Al Jeul', 'code' => 'CC-1', 'is_active' => true]);

        $this->actingAs($owner)->get(route('app.recurring-journal-entries.create'))
            ->assertOk()->assertSee(__('Cost centre'));
    }
}
