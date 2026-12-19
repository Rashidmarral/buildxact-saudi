<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PendingManualJournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class JournalCsvImportTest extends TestCase
{
    use RefreshDatabase;

    private function setUpUser(array $companyExtra = []): array
    {
        $company = Company::create(['name' => 'JI Co.', 'slug' => 'ji-'.uniqid(), 'currency' => 'SAR'] + $companyExtra);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return [$company, User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active'])];
    }

    private function upload($owner, string $body)
    {
        return $this->actingAs($owner)->post(route('app.journals.import.store'), ['file' => UploadedFile::fake()->createWithContent('j.csv', $body)]);
    }

    public function test_balanced_entries_post_and_bad_ones_are_skipped_with_reasons(): void
    {
        [$company, $owner] = $this->setUpUser();
        $body = "reference,date,description,account_code,debit,credit,memo\n"
            ."OB-1,2026-01-01,Opening balances,1000,\"50,000.00\",,Cash\n"
            ."OB-1,2026-01-01,Opening balances,3000,,50000,Capital\n"
            ."BAD-1,2026-01-05,Unbalanced,1000,100,,\n"
            ."BAD-1,2026-01-05,Unbalanced,3000,,90,\n"
            ."BAD-2,2026-01-06,Unknown account,9999,10,,\n"
            ."BAD-2,2026-01-06,Unknown account,3000,,10,\n";

        $this->upload($owner, $body)->assertRedirect(route('app.journals.import'));
        $result = session('import_result');

        $this->assertSame(1, $result['imported']);
        $this->assertSame(3, $result['total']);
        $this->assertCount(2, $result['errors']);
        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->firstOrFail();
        $this->assertSame('[OB-1] Opening balances', $entry->description);
        $this->assertSame(50000.0, $entry->totalDebit());

        // Re-uploading the same file does not duplicate the entry.
        $this->upload($owner, $body);
        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
    }

    public function test_a_locked_period_blocks_an_entry_and_the_rest_still_import(): void
    {
        [$company, $owner] = $this->setUpUser(['accounting_lock_date' => '2026-01-31']);
        $body = "reference,date,description,account_code,debit,credit\n"
            ."OLD,2026-01-15,Locked,1000,5,\nOLD,2026-01-15,Locked,3000,,5\n"
            ."NEW,2026-03-15,Open,1000,5,\nNEW,2026-03-15,Open,3000,,5\n";

        $this->upload($owner, $body);
        $this->assertSame(1, session('import_result')['imported']);
        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
    }

    public function test_entries_over_the_approval_threshold_go_to_the_queue(): void
    {
        [$company, $owner] = $this->setUpUser(['manual_journal_approval_threshold' => 1000]);
        $body = "reference,date,description,account_code,debit,credit\nBIG,2026-03-01,Large,1000,5000,\nBIG,2026-03-01,Large,3000,,5000\n";

        $this->upload($owner, $body);
        $this->assertSame(0, JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->count());
        $this->assertSame(1, PendingManualJournalEntry::where('company_id', $company->id)->where('status', 'pending_approval')->count());
    }

    public function test_the_screens_load(): void
    {
        [, $owner] = $this->setUpUser();
        $this->actingAs($owner)->get(route('app.journals.import'))->assertOk()->assertSee('Import journal entries');
        $this->actingAs($owner)->get(route('app.journals.import.template'))->assertOk();
        $this->actingAs($owner)->get(route('app.journals.index'))->assertOk()->assertSee('Import CSV');
    }
}
