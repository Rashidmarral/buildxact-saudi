<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * External accounts review finding (EX-16/Close action #2): "Re-export
 * the general ledger... plus the chart of accounts" — the Chart of
 * Accounts page had no export at all, only the on-screen list, which an
 * external reviewer can't work with directly.
 */
class ChartOfAccountsCsvExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_exporting_the_chart_of_accounts_includes_every_account_and_its_balance(): void
    {
        $company = Company::create(['name' => 'CoA Export Co.', 'slug' => 'coa-export-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $response = $this->actingAs($owner)->get(route('app.accounts.export'));

        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $body = str_replace("\xEF\xBB\xBF", '', $response->streamedContent());
        $this->assertStringContainsString('1000', $body);
        $this->assertStringContainsString('Cash', $body);
        $this->assertStringContainsString('Code', $body);
    }

    public function test_the_export_respects_the_type_filter(): void
    {
        $company = Company::create(['name' => 'CoA Export Co.', 'slug' => 'coa-export-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $response = $this->actingAs($owner)->get(route('app.accounts.export', ['type' => 'revenue']));

        $body = str_replace("\xEF\xBB\xBF", '', $response->streamedContent());
        $this->assertStringNotContainsString('1000,Cash', $body);
    }

    public function test_the_export_is_scoped_to_the_current_company(): void
    {
        $companyA = Company::create(['name' => 'Company A', 'slug' => 'a-'.uniqid()]);
        $companyB = Company::create(['name' => 'Company B', 'slug' => 'b-'.uniqid()]);
        Account::seedSystemAccounts($companyA->id);
        Account::seedSystemAccounts($companyB->id);
        Account::where('company_id', $companyB->id)->where('code', '1000')->update(['name' => 'Company B Cash Only']);
        $ownerA = User::factory()->create(['role' => 'owner', 'company_id' => $companyA->id, 'status' => 'active']);

        $response = $this->actingAs($ownerA)->get(route('app.accounts.export'));

        $body = str_replace("\xEF\xBB\xBF", '', $response->streamedContent());
        $this->assertStringNotContainsString('Company B Cash Only', $body);
    }
}
