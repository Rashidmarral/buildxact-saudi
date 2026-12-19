<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "There is no option to manage journal entries like edit or delete...
 * if someone makes a wrong journal entry how we will manage it, also add
 * sorting option to find the entries in a better way." A posted journal
 * entry is never edited or deleted directly — that would destroy the
 * audit trail double-entry accounting exists to preserve — so the real
 * answer is: a manual entry already has a "Reverse" action (see
 * ManualJournalEntryTest), and a document-generated entry is corrected by
 * voiding/editing the document that created it. What was actually
 * missing: the journal entry page gave no hint of that for a
 * document-generated entry (the Reverse button/explanation only ever
 * covered the manual case), and the journal list had no way to sort by
 * anything but the default newest-first order.
 */
class JournalEntryManagementTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Ledger Co.', 'slug' => 'ledger-'.uniqid()]);
        Account::seedSystemAccounts($company->id);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_a_bill_sourced_entry_links_to_the_bill_instead_of_offering_reverse(): void
    {
        $owner = $this->makeOwner();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Supplier']);
        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id,
            'bill_number' => 'BILL-1', 'status' => 'posted', 'bill_date' => now()->toDateString(),
            'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);
        $entry = JournalEntry::create([
            'company_id' => $owner->company_id, 'entry_number' => 'JE-00001', 'entry_date' => now(),
            'source_type' => 'bill', 'source_id' => $bill->id, 'description' => 'Bill posting',
        ]);

        $response = $this->actingAs($owner)->get(route('app.journals.show', $entry));

        $response->assertOk();
        $response->assertSee(__('Generated automatically — to correct a mistake, fix or void the record that created it rather than editing this entry.'));
        $response->assertSee(route('app.bills.show', $bill), false);
        $response->assertDontSee(route('app.journals.reverse', $entry), false);
    }

    public function test_an_unmapped_source_type_shows_the_explanation_with_no_broken_link(): void
    {
        $owner = $this->makeOwner();
        $entry = JournalEntry::create([
            'company_id' => $owner->company_id, 'entry_number' => 'JE-00002', 'entry_date' => now(),
            'source_type' => 'payroll_run', 'source_id' => 1, 'description' => 'Payroll run',
        ]);

        $response = $this->actingAs($owner)->get(route('app.journals.show', $entry));

        $response->assertOk();
        $response->assertSee(__('Generated automatically — to correct a mistake, fix or void the record that created it rather than editing this entry.'));
        $response->assertDontSee(__('Open :label', ['label' => 'Payroll run']));
    }

    public function test_a_manual_entry_shows_no_source_document_explanation(): void
    {
        $owner = $this->makeOwner();
        $entry = JournalEntry::create([
            'company_id' => $owner->company_id, 'entry_number' => 'JE-00003', 'entry_date' => now(),
            'source_type' => 'manual', 'source_id' => 999, 'description' => 'Adjustment',
        ]);

        $response = $this->actingAs($owner)->get(route('app.journals.show', $entry));

        $response->assertOk();
        $response->assertDontSee(__('Generated automatically — to correct a mistake, fix or void the record that created it rather than editing this entry.'));
    }

    private function addBalancedLines(JournalEntry $entry, int $companyId, float $amount): void
    {
        $cash = Account::where('company_id', $companyId)->where('code', '1000')->firstOrFail();
        $equity = Account::where('company_id', $companyId)->where('code', '3000')->firstOrFail();

        JournalEntryLine::create(['journal_entry_id' => $entry->id, 'account_id' => $cash->id, 'debit' => $amount, 'credit' => 0]);
        JournalEntryLine::create(['journal_entry_id' => $entry->id, 'account_id' => $equity->id, 'debit' => 0, 'credit' => $amount]);
    }

    private function makeThreeEntries($ownerCompanyId): void
    {
        $small = JournalEntry::create(['company_id' => $ownerCompanyId, 'entry_number' => 'JE-00010', 'entry_date' => '2026-01-05', 'source_type' => 'bill', 'source_id' => 1, 'description' => 'Small']);
        $big = JournalEntry::create(['company_id' => $ownerCompanyId, 'entry_number' => 'JE-00011', 'entry_date' => '2026-01-10', 'source_type' => 'invoice', 'source_id' => 2, 'description' => 'Big']);
        $medium = JournalEntry::create(['company_id' => $ownerCompanyId, 'entry_number' => 'JE-00012', 'entry_date' => '2026-01-01', 'source_type' => 'expense', 'source_id' => 3, 'description' => 'Medium']);

        $this->addBalancedLines($small, $ownerCompanyId, 100);
        $this->addBalancedLines($big, $ownerCompanyId, 900);
        $this->addBalancedLines($medium, $ownerCompanyId, 500);
    }

    public function test_entries_can_be_sorted_by_date_ascending_and_descending(): void
    {
        $owner = $this->makeOwner();
        $this->makeThreeEntries($owner->company_id);

        $asc = $this->actingAs($owner)->get(route('app.journals.index', ['sort' => 'entry_date', 'direction' => 'asc']));
        $asc->assertOk();
        $this->assertLessThan(
            strpos($asc->getContent(), 'JE-00011'),
            strpos($asc->getContent(), 'JE-00012'),
            'Ascending by date must put 2026-01-01 (JE-00012) before 2026-01-10 (JE-00011).'
        );

        $desc = $this->actingAs($owner)->get(route('app.journals.index', ['sort' => 'entry_date', 'direction' => 'desc']));
        $desc->assertOk();
        $this->assertLessThan(
            strpos($desc->getContent(), 'JE-00012'),
            strpos($desc->getContent(), 'JE-00011'),
            'Descending by date must put 2026-01-10 (JE-00011) before 2026-01-01 (JE-00012).'
        );
    }

    public function test_entries_can_be_sorted_by_entry_number(): void
    {
        $owner = $this->makeOwner();
        $this->makeThreeEntries($owner->company_id);

        $desc = $this->actingAs($owner)->get(route('app.journals.index', ['sort' => 'entry_number', 'direction' => 'desc']));

        $desc->assertOk();
        $this->assertLessThan(
            strpos($desc->getContent(), 'JE-00010'),
            strpos($desc->getContent(), 'JE-00012'),
            'Descending by entry number must put JE-00012 before JE-00010.'
        );
    }

    public function test_entries_can_be_sorted_by_amount(): void
    {
        $owner = $this->makeOwner();
        $this->makeThreeEntries($owner->company_id);

        $desc = $this->actingAs($owner)->get(route('app.journals.index', ['sort' => 'total_debit', 'direction' => 'desc']));

        $desc->assertOk();
        $this->assertLessThan(
            strpos($desc->getContent(), 'JE-00010'),
            strpos($desc->getContent(), 'JE-00011'),
            'Descending by amount must put the 900 entry (JE-00011) before the 100 entry (JE-00010).'
        );
    }

    public function test_an_unrecognized_sort_column_falls_back_to_the_default_without_erroring(): void
    {
        $owner = $this->makeOwner();
        $this->makeThreeEntries($owner->company_id);

        $response = $this->actingAs($owner)->get(route('app.journals.index', ['sort' => 'id; DROP TABLE accounts']));

        $response->assertOk();
    }

    public function test_the_column_headers_toggle_sort_direction_and_the_filter_form_preserves_it(): void
    {
        $owner = $this->makeOwner();
        $this->makeThreeEntries($owner->company_id);

        // Default view (no explicit sort) must offer a link that would
        // switch to ascending-by-date — Blade escapes the "&" between
        // query params as "&amp;" in the rendered href, so check for that
        // literally rather than the unescaped URL route() returns.
        $response = $this->actingAs($owner)->get(route('app.journals.index'));
        $response->assertOk();
        $response->assertSee(htmlspecialchars(route('app.journals.index', ['sort' => 'entry_date', 'direction' => 'asc'])), false);

        // Once sorted ascending by date, the filter form must carry that
        // choice forward as hidden fields instead of silently dropping it
        // on the next "Filter" submit.
        $sorted = $this->actingAs($owner)->get(route('app.journals.index', ['sort' => 'entry_date', 'direction' => 'asc']));
        $sorted->assertOk();
        $sorted->assertSee('name="sort" value="entry_date"', false);
        $sorted->assertSee('name="direction" value="asc"', false);
    }
}
