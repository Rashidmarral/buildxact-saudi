<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AiDocumentDraft;
use App\Models\Company;
use App\Models\CompanyOverride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "give AI the document, he will fix all the issues" — a human uploads
 * a document; Claude reads it and drafts a balanced journal entry.
 * QUEUE_CONNECTION=sync in tests, so ExtractAiDocumentDraft runs inline
 * during the upload request itself.
 */
class AiDocumentDraftUploadTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'AI Draft Co.', 'slug' => 'ai-draft-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        CompanyOverride::create(['company_id' => $company->id, 'type' => 'feature', 'key' => 'ai_document_drafting', 'value' => '1', 'reason' => 'test']);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function fakeExtraction(Company $company, array $overrides = []): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $expense = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();

        Http::fake(['api.anthropic.com/*' => Http::response([
            'stop_reason' => 'tool_use',
            'content' => [[
                'type' => 'tool_use',
                'id' => 'toolu_1',
                'name' => 'draft_accounting_entry',
                'input' => array_merge([
                    'classification' => 'expense',
                    'confidence' => 0.9,
                    'reasoning' => 'This looks like a fuel receipt.',
                    'vendor_name' => 'Fuel Station',
                    'document_date' => now()->toDateString(),
                    'subtotal' => 100,
                    'vat_amount' => 15,
                    'total_amount' => 115,
                    'lines' => [
                        ['account_code_guess' => $expense->code, 'debit' => 115, 'credit' => null, 'memo' => 'Fuel'],
                        ['account_code_guess' => $cash->code, 'debit' => null, 'credit' => 115, 'memo' => null],
                    ],
                ], $overrides),
            ]],
        ], 200)]);
    }

    public function test_uploading_a_document_creates_a_processing_draft_and_extracts_it(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $this->fakeExtraction($company);

        $response = $this->actingAs($owner)->post(route('app.ai-documents.store'), [
            'file' => UploadedFile::fake()->image('receipt.jpg'),
        ]);

        $draft = AiDocumentDraft::where('company_id', $company->id)->first();
        $response->assertRedirect(route('app.ai-documents.show', $draft));
        $this->assertSame('needs_review', $draft->status);
        $this->assertSame('expense', $draft->classification);
        $this->assertSame('Fuel Station', $draft->vendor_name);
        $this->assertCount(2, $draft->lines);

        $expense = Account::where('company_id', $company->id)->where('code', '5100')->firstOrFail();
        $this->assertSame($expense->id, $draft->lines[0]['account_id']);
    }

    public function test_a_line_with_an_unrecognized_account_code_is_dropped_not_invented(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $this->fakeExtraction($company, [
            'lines' => [['account_code_guess' => '9999-does-not-exist', 'debit' => 115, 'credit' => null, 'memo' => null]],
        ]);

        $this->actingAs($owner)->post(route('app.ai-documents.store'), [
            'file' => UploadedFile::fake()->image('receipt.jpg'),
        ]);

        $draft = AiDocumentDraft::where('company_id', $company->id)->first();
        $this->assertSame('needs_review', $draft->status);
        $this->assertSame([], $draft->lines);
    }

    public function test_a_pdf_upload_is_sent_as_a_document_content_block(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $this->fakeExtraction($company);

        $this->actingAs($owner)->post(route('app.ai-documents.store'), [
            'file' => UploadedFile::fake()->create('statement.pdf', 10, 'application/pdf'),
        ]);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return ($body['messages'][0]['content'][0]['type'] ?? null) === 'document';
        });
    }

    public function test_a_disallowed_file_type_is_rejected(): void
    {
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $response = $this->actingAs($owner)->post(route('app.ai-documents.store'), [
            'file' => UploadedFile::fake()->create('notes.docx', 10, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
        ]);

        $response->assertSessionHasErrors('file');
        $this->assertSame(0, AiDocumentDraft::where('company_id', $company->id)->count());
    }

    public function test_a_company_without_the_module_override_is_blocked(): void
    {
        $company = Company::create(['name' => 'No Module Co.', 'slug' => 'no-module-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = $this->makeOwner($company);

        $this->actingAs($owner)->get(route('app.ai-documents.index'))->assertRedirect(route('app.dashboard'));
        $this->actingAs($owner)->get(route('app.ai-documents.create'))->assertRedirect(route('app.dashboard'));
    }
}
