<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\Accounting\AssetDepreciationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class FixedAssetImportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function setUpCompany(): User
    {
        $company = Company::create(['name' => 'FA Co', 'slug' => 'fa-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        return $owner;
    }

    private function csv(string $body): UploadedFile
    {
        $header = "name,acquisition_date,acquisition_cost,useful_life_years,salvage_value,depreciation_method,accumulated_depreciation,as_of_date,serial_number,category,branch,notes\n";

        return UploadedFile::fake()->createWithContent('assets.csv', $header.$body);
    }

    public function test_assets_import_as_an_opening_position_and_depreciation_resumes_after_the_as_of_month(): void
    {
        $owner = $this->setUpCompany();
        $company = $owner->company;

        $this->post(route('app.fixed-assets.import.store'), ['file' => $this->csv(
            "Van,2023-03-01,60000,5,5000,straight_line,24000,2026-12-31,V1,,,\n"
            ."Laptop,2026-06-15,4500,3,0,straight_line,0,2026-12-31,,,,\n"
        )])->assertRedirect(route('app.fixed-assets.import'));

        $van = FixedAsset::where('name', 'Van')->firstOrFail();
        $this->assertEquals(24000.00, (float) $van->accumulated_depreciation);
        $this->assertEquals('2026-12-31', $van->depreciation_opening_date->toDateString());

        // Opening journal for the van: Dr cost 60000 / Cr accumulated 24000 / Cr equity 36000.
        $entry = JournalEntry::where('company_id', $company->id)->where('source_type', 'fixed_asset_opening')->where('source_id', $van->id)->firstOrFail();
        $this->assertEquals(60000.00, (float) JournalEntryLine::where('journal_entry_id', $entry->id)->sum('debit'));
        $this->assertEquals(60000.00, (float) JournalEntryLine::where('journal_entry_id', $entry->id)->sum('credit'));
        $equity = Account::where('company_id', $company->id)->where('code', '3000')->first();
        $this->assertEquals(36000.00, (float) JournalEntryLine::where('journal_entry_id', $entry->id)->where('account_id', $equity->id)->sum('credit'));

        // Catch-up must not re-depreciate months already covered by the opening figure:
        // only 2027-01 (and later) is posted for the van.
        Carbon::setTestNow('2027-01-20');
        app(AssetDepreciationService::class)->postCatchUpForCompany($company);
        $van->refresh();
        $this->assertEquals(24000.00 + 916.67, round((float) $van->accumulated_depreciation, 2));
        $this->assertSame(1, JournalEntry::where('company_id', $company->id)->where('source_type', 'fixed_asset_depreciation')
            ->whereBetween('source_id', [$van->id * 1_000_000, ($van->id + 1) * 1_000_000 - 1])->count());

        // An asset with no opening depreciation keeps the normal behaviour (no opening date).
        $this->assertNull(FixedAsset::where('name', 'Laptop')->first()->depreciation_opening_date);
    }

    public function test_bad_rows_are_skipped_with_reasons_and_reimport_is_a_noop(): void
    {
        $this->setUpCompany();
        $body = "Good,2024-01-01,1000,5,0,straight_line,100,2026-12-31,G1,,,\n"
            ."Too much,2024-01-01,1000,5,0,straight_line,2000,2026-12-31,,,,\n"
            ."Bad method,2024-01-01,1000,5,0,magic,0,2026-12-31,,,,\n"
            ."Future,2027-05-01,1000,5,0,straight_line,0,2026-12-31,,,,\n"
            ."Unknown cat,2024-01-01,1000,5,0,straight_line,0,2026-12-31,,Nope,,\n";

        $res = $this->post(route('app.fixed-assets.import.store'), ['file' => $this->csv($body)]);
        $res->assertRedirect();
        $result = session('import_result');
        $this->assertSame(1, $result['imported']);
        $this->assertSame(5, $result['total']);
        $this->assertCount(4, $result['errors']);
        $this->assertSame(1, FixedAsset::count());

        $this->post(route('app.fixed-assets.import.store'), ['file' => $this->csv("Good,2024-01-01,1000,5,0,straight_line,100,2026-12-31,G1,,,\n")]);
        $this->assertSame(0, session('import_result')['imported']);
        $this->assertSame(1, FixedAsset::count());
    }

    public function test_page_and_template_load(): void
    {
        $this->setUpCompany();
        $this->get(route('app.fixed-assets.import'))->assertOk()->assertSee('Import fixed assets');
        $this->get(route('app.fixed-assets.import.template'))->assertOk();
        $this->get(route('app.fixed-assets.index'))->assertOk()->assertSee('Import CSV');
    }
}
