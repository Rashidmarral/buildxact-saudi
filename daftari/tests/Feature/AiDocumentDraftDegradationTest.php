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
 * Same failure-mode discipline as ReceiptOcrService: a missing/unset
 * Anthropic API key must never block the upload itself, never make a
 * real network call, and must still leave the document in a state a
 * human can act on by hand.
 */
class AiDocumentDraftDegradationTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'No Key Co.', 'slug' => 'no-key-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        CompanyOverride::create(['company_id' => $company->id, 'type' => 'feature', 'key' => 'ai_document_drafting', 'value' => '1', 'reason' => 'test']);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_an_upload_still_succeeds_with_no_api_key_configured_and_makes_no_network_call(): void
    {
        config(['services.anthropic.key' => null]);
        Http::fake();
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);

        $response = $this->actingAs($owner)->post(route('app.ai-documents.store'), [
            'file' => UploadedFile::fake()->image('receipt.jpg'),
        ]);

        $draft = AiDocumentDraft::where('company_id', $company->id)->first();
        $response->assertRedirect(route('app.ai-documents.show', $draft));
        $this->assertSame('failed', $draft->status);
        $this->assertNotNull($draft->ai_error);
        Http::assertNothingSent();
    }

    public function test_the_review_page_still_renders_for_a_failed_extraction_so_a_human_can_act_by_hand(): void
    {
        config(['services.anthropic.key' => null]);
        $company = $this->makeCompany();
        $owner = $this->makeOwner($company);
        $draft = AiDocumentDraft::create([
            'company_id' => $company->id, 'file_path' => 'ai-document-drafts/fake.jpg',
            'file_original_name' => 'fake.jpg', 'file_mime_type' => 'image/jpeg', 'file_size' => 100,
            'status' => 'failed', 'ai_error' => 'The AI assistant is not set up for this account yet.',
        ]);

        $response = $this->actingAs($owner)->get(route('app.ai-documents.show', $draft));

        $response->assertOk();
        $response->assertSee('The AI assistant is not set up for this account yet.');
    }
}
