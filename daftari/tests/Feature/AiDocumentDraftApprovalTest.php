<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AiDocumentDraft;
use App\Models\Company;
use App\Models\CompanyOverride;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * approve()/reject() mirror ManualJournalEntryController::approvePending()/
 * rejectPending() line for line — the AI only ever drafts; a human must
 * explicitly approve before anything posts to the real ledger.
 */
class AiDocumentDraftApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'AI Approval Co.', 'slug' => 'ai-approval-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        CompanyOverride::create(['company_id' => $company->id, 'type' => 'feature', 'key' => 'ai_document_drafting', 'value' => '1', 'reason' => 'test']);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeDraft(Company $company, ?int $createdBy = null): AiDocumentDraft
    {
        $expense = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        return AiDocumentDraft::create([
            'company_id' => $company->id, 'file_path' => 'ai-document-drafts/fake.jpg',
            'file_original_name' => 'fake.jpg', 'file_mime_type' => 'image/jpeg', 'file_size' => 100,
            'classification' => 'expense', 'confidence' => 0.9, 'vendor_name' => 'Fuel Station',
            'document_date' => now()->toDateString(),
            'lines' => [
                ['account_id' => $expense->id, 'debit' => 115, 'credit' => null, 'memo' => 'Fuel'],
                ['account_id' => $cash->id, 'debit' => null, 'credit' => 115, 'memo' => null],
            ],
            'status' => 'needs_review', 'created_by' => $createdBy,
        ]);
    }

    public function test_approving_a_draft_posts_a_balanced_journal_entry(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $draft = $this->makeDraft($company, $owner->id);

        $response = $this->actingAs($owner)->post(route('app.ai-documents.approve', $draft));

        $draft->refresh();
        $this->assertSame('approved', $draft->status);
        $this->assertNotNull($draft->journal_entry_id);
        $this->assertSame($owner->id, $draft->approved_by);
        $entry = JournalEntry::find($draft->journal_entry_id);
        $this->assertSame(115.0, $entry->totalDebit());
        $this->assertSame(115.0, $entry->totalCredit());
        $response->assertRedirect(route('app.journals.show', $entry));
    }

    public function test_rejecting_a_draft_never_touches_the_ledger(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $draft = $this->makeDraft($company, $owner->id);

        $response = $this->actingAs($owner)->post(route('app.ai-documents.reject', $draft), ['rejection_reason' => 'Not a real expense']);

        $draft->refresh();
        $this->assertSame('rejected', $draft->status);
        $this->assertNull($draft->journal_entry_id);
        $this->assertSame('Not a real expense', $draft->rejection_reason);
        $this->assertSame(0, JournalEntry::where('company_id', $company->id)->count());
        $response->assertRedirect(route('app.ai-documents.index'));
    }

    public function test_an_unbalanced_draft_cannot_be_approved(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $draft = $this->makeDraft($company, $owner->id);
        $draft->update(['lines' => [
            ['account_id' => $draft->lines[0]['account_id'], 'debit' => 200, 'credit' => null],
            ['account_id' => $draft->lines[1]['account_id'], 'debit' => null, 'credit' => 115],
        ]]);

        $response = $this->actingAs($owner)->post(route('app.ai-documents.approve', $draft));

        $response->assertSessionHasErrors('approve');
        $this->assertSame('needs_review', $draft->fresh()->status);
    }

    public function test_the_uploader_cannot_approve_their_own_draft_when_a_second_user_exists(): void
    {
        $company = $this->makeCompany();
        $uploader = $this->makeOwner($company);
        User::factory()->create(['role' => 'staff', 'company_id' => $company->id, 'status' => 'active']);
        $draft = $this->makeDraft($company, $uploader->id);

        $response = $this->actingAs($uploader)->post(route('app.ai-documents.approve', $draft));

        $response->assertSessionHasErrors('approve');
        $this->assertSame('needs_review', $draft->fresh()->status);
    }

    public function test_a_sole_owner_can_approve_their_own_draft(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $draft = $this->makeDraft($company, $owner->id);

        $this->actingAs($owner)->post(route('app.ai-documents.approve', $draft));

        $this->assertSame('approved', $draft->fresh()->status);
    }

    public function test_a_company_cannot_approve_reject_or_view_another_companys_draft(): void
    {
        $companyA = $this->makeCompany();
        $ownerA = $this->makeOwner($companyA);
        $companyB = $this->makeCompany();
        $draftB = $this->makeDraft($companyB);

        $this->actingAs($ownerA)->get(route('app.ai-documents.show', $draftB))->assertNotFound();
        $this->actingAs($ownerA)->post(route('app.ai-documents.approve', $draftB))->assertNotFound();
        $this->actingAs($ownerA)->post(route('app.ai-documents.reject', $draftB))->assertNotFound();
    }
}
