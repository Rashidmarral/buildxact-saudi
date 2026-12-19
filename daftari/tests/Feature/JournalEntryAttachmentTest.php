<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * "No attachments on Manual Journal Entries" — mirrors
 * ExpenseController::storeAttachment()/destroyAttachment(), including the
 * same 6-year record-retention protection.
 */
class JournalEntryAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwnerAndEntry(): array
    {
        $company = Company::create(['name' => 'Attach Co.', 'slug' => 'attachco-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();
        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => now()->toDateString(), 'description' => 'Opening float',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 500, 'credit' => 0],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 500],
            ],
        ]);
        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->firstOrFail();

        return [$company, $owner, $entry];
    }

    public function test_a_file_can_be_attached_to_a_journal_entry(): void
    {
        [, $owner, $entry] = $this->makeOwnerAndEntry();
        Storage::fake('public');

        $response = $this->actingAs($owner)->post(route('app.journals.attachments.store', $entry), [
            'file' => UploadedFile::fake()->create('bank-notice.pdf', 100, 'application/pdf'),
        ]);

        $response->assertSessionDoesntHaveErrors();
        $attachment = Attachment::where('attachable_type', JournalEntry::class)->where('attachable_id', $entry->id)->first();
        $this->assertNotNull($attachment);
        $this->assertSame('bank-notice.pdf', $attachment->original_name);
        Storage::disk('public')->assertExists($attachment->path);
    }

    public function test_a_recent_attachment_cannot_be_removed_within_the_retention_window(): void
    {
        [, $owner, $entry] = $this->makeOwnerAndEntry();
        Storage::fake('public');

        $this->actingAs($owner)->post(route('app.journals.attachments.store', $entry), [
            'file' => UploadedFile::fake()->create('notice.pdf', 50, 'application/pdf'),
        ]);
        $attachment = Attachment::where('attachable_id', $entry->id)->first();

        $response = $this->actingAs($owner)->delete(route('app.journals.attachments.destroy', [$entry, $attachment]));

        $response->assertSessionHasErrors('attachment');
        $this->assertNotNull(Attachment::find($attachment->id));
    }

    public function test_an_old_attachment_past_retention_can_be_removed(): void
    {
        [$company, $owner, $entry] = $this->makeOwnerAndEntry();
        Storage::fake('public');
        $entry->update(['entry_date' => now()->subYears(7)]);

        $this->actingAs($owner)->post(route('app.journals.attachments.store', $entry), [
            'file' => UploadedFile::fake()->create('old-notice.pdf', 50, 'application/pdf'),
        ]);
        $attachment = Attachment::where('attachable_id', $entry->id)->first();

        $this->actingAs($owner)->delete(route('app.journals.attachments.destroy', [$entry, $attachment]))
            ->assertSessionDoesntHaveErrors();

        $this->assertNull(Attachment::find($attachment->id));
    }

    public function test_an_attachment_cannot_be_removed_through_a_different_journal_entry(): void
    {
        [$company, $owner, $entry] = $this->makeOwnerAndEntry();
        Storage::fake('public');

        $this->actingAs($owner)->post(route('app.journals.attachments.store', $entry), [
            'file' => UploadedFile::fake()->create('notice.pdf', 50, 'application/pdf'),
        ]);
        $attachment = Attachment::where('attachable_id', $entry->id)->first();

        $cash = Account::where('company_id', $company->id)->where('code', '1000')->first();
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();
        $this->actingAs($owner)->post(route('app.journals.manual.store'), [
            'entry_date' => now()->toDateString(), 'description' => 'Unrelated entry',
            'lines' => [
                ['account_id' => $cash->id, 'debit' => 10, 'credit' => 0],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => 10],
            ],
        ]);
        $otherEntry = JournalEntry::where('company_id', $company->id)->where('description', 'Unrelated entry')->firstOrFail();

        $this->actingAs($owner)->delete(route('app.journals.attachments.destroy', [$otherEntry, $attachment]))
            ->assertNotFound();

        $this->assertNotNull(Attachment::find($attachment->id));
    }
}
