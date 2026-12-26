<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * External accounts review finding: the review's own correcting-entry
 * proposals each carry a "Project / CC" column, but a Manual Journal
 * Entry had no way to tag a cost centre on any line at all — not in the
 * form, not in validation, not even passed through to the posting layer
 * — even though JournalEntryLine's own cost_center_id column (used by
 * every document-sourced posting) already existed. Reclassifying a cost
 * to the correct project via a manual entry (e.g. EX-06/CJE-02) silently
 * landed "Unassigned" in cost-centre reporting without this.
 */
class ManualJournalEntryCostCenterTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Manual JE CC Co.', 'slug' => 'manual-je-cc-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        Role::seedSystemRoles($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_a_manual_entry_line_can_be_tagged_to_a_cost_centre(): void
    {
        [$company, $owner] = $this->makeOwner();
        $costCenter = CostCenter::create(['company_id' => $company->id, 'name' => 'Sada Al Jeul', 'code' => 'CC-1', 'is_active' => true]);
        $directCost = Account::where('company_id', $company->id)->where('code', '5000')->first();
        $opex = Account::where('company_id', $company->id)->where('code', '5100')->first();

        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => now()->toDateString(),
            'description' => 'Reclassify asphalt cost to direct project cost',
            'lines' => [
                ['account_id' => $directCost->id, 'debit' => 1000, 'credit' => 0, 'cost_center_id' => $costCenter->id],
                ['account_id' => $opex->id, 'debit' => 0, 'credit' => 1000],
            ],
        ])->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->first();
        $taggedLine = $entry->lines()->where('account_id', $directCost->id)->first();
        $untaggedLine = $entry->lines()->where('account_id', $opex->id)->first();

        $this->assertSame($costCenter->id, $taggedLine->cost_center_id);
        $this->assertNull($untaggedLine->cost_center_id);
    }

    public function test_a_cost_centre_from_another_company_is_rejected(): void
    {
        [$company, $owner] = $this->makeOwner();
        $otherCompany = Company::create(['name' => 'Other Co.', 'slug' => 'other-'.uniqid()]);
        $foreignCostCenter = CostCenter::create(['company_id' => $otherCompany->id, 'name' => 'Foreign', 'code' => 'CC-X', 'is_active' => true]);
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();

        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => now()->toDateString(),
            'description' => 'Owner capital injection',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 5000, 'credit' => 0, 'cost_center_id' => $foreignCostCenter->id],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 5000],
            ],
        ])->assertSessionHasErrors('lines.0.cost_center_id');
    }

    public function test_leaving_cost_centre_blank_posts_with_no_tag(): void
    {
        [$company, $owner] = $this->makeOwner();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();

        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => now()->toDateString(),
            'description' => 'Owner capital injection',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 5000, 'credit' => 0],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 5000],
            ],
        ])->assertSessionDoesntHaveErrors();

        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->first();
        $this->assertTrue($entry->lines->every(fn ($line) => $line->cost_center_id === null));
    }

    public function test_the_create_form_shows_a_cost_centre_column_only_when_cost_centres_exist(): void
    {
        [$company, $owner] = $this->makeOwner();

        $this->actingAs($owner)->get(route('app.journals.manual.create'))
            ->assertOk()->assertDontSee(__('Cost centre'));

        CostCenter::create(['company_id' => $company->id, 'name' => 'Sada Al Jeul', 'code' => 'CC-1', 'is_active' => true]);

        $this->actingAs($owner)->get(route('app.journals.manual.create'))
            ->assertOk()->assertSee(__('Cost centre'));
    }
}
