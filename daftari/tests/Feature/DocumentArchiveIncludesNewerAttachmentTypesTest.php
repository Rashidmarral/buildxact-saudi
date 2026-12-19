<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Attachment;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Found while verifying an external accounts review's own fix guide:
 * the Document Archive ("a single place to actually FIND everything at
 * year-end") never listed journal entry, fixed asset, or project
 * attachments — all three features were added after this controller
 * was first written, and nobody added them to its TYPES list. Anything
 * uploaded through them (e.g. the equity/EOSB/project-contract
 * documentation this review itself asks for) was invisible here.
 */
class DocumentArchiveIncludesNewerAttachmentTypesTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndOwner(): array
    {
        $company = Company::create(['name' => 'Archive Gap Co.', 'slug' => 'archive-gap-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function attach(\Illuminate\Database\Eloquent\Model $model, Company $company, User $uploader, string $name): Attachment
    {
        return $model->attachments()->create([
            'company_id' => $company->id,
            'uploaded_by' => $uploader->id,
            'original_name' => $name,
            'path' => 'fake/path/'.$name,
            'size' => 1024,
            'mime_type' => 'application/pdf',
        ]);
    }

    public function test_a_journal_entry_attachment_appears_in_the_archive(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $entry = JournalEntry::create([
            'company_id' => $company->id, 'entry_number' => 'JE-00001', 'entry_date' => now()->toDateString(),
            'source_type' => 'manual', 'description' => 'Capital',
        ]);
        $this->attach($entry, $company, $owner, 'articles-of-association.pdf');

        $response = $this->actingAs($owner)->get(route('app.documents.index'));

        $response->assertOk()->assertSee('articles-of-association.pdf')->assertSee('JE-00001')
            ->assertSee(route('app.journals.show', $entry), false);
    }

    public function test_a_fixed_asset_attachment_appears_in_the_archive(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $asset = FixedAsset::create([
            'company_id' => $company->id, 'asset_code' => 'FA-00001', 'name' => 'Hyundai Loader',
            'acquisition_date' => now()->toDateString(), 'acquisition_cost' => 90000, 'useful_life_years' => 4,
        ]);
        $this->attach($asset, $company, $owner, 'ownership-transfer.pdf');

        $response = $this->actingAs($owner)->get(route('app.documents.index', ['type' => 'fixed_asset']));

        $response->assertOk()->assertSee('ownership-transfer.pdf')->assertSee('FA-00001')
            ->assertSee(route('app.fixed-assets.show', $asset), false);
    }

    public function test_a_project_attachment_appears_in_the_archive(): void
    {
        [$company, $owner] = $this->makeCompanyAndOwner();
        $project = Project::create(['company_id' => $company->id, 'code' => 'PRJ-1', 'name' => 'Sada Al Jeul', 'status' => 'active']);
        $this->attach($project, $company, $owner, 'contract.pdf');

        $response = $this->actingAs($owner)->get(route('app.documents.index', ['type' => 'project']));

        $response->assertOk()->assertSee('contract.pdf')->assertSee('PRJ-1')
            ->assertSee(route('app.projects.show', $project), false);
    }
}
