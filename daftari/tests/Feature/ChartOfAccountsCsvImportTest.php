<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ChartOfAccountsCsvImportTest extends TestCase
{
    use RefreshDatabase;

    private function setUpUser(): array
    {
        $company = Company::create(['name' => 'Import Co.', 'slug' => 'imp-'.uniqid(), 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return [$company, User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active'])];
    }

    private function csv(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('coa.csv', $body);
    }

    public function test_it_imports_accounts_with_defaults_parents_and_reports_bad_rows(): void
    {
        [$company, $owner] = $this->setUpUser();
        $body = "code,name,name_ar,type,normal_balance,category,parent_code\n"
            ."2000-010,Al Noor Trading,النور,liability,,Accounts Payable,2000\n"
            ."2000-011,Child of the new one,,liability,credit,,2000-010\n"
            ."5400,Office Supplies,,Expense,,Operating Expenses,\n"
            ."1000,Duplicate of Cash,,asset,,,\n"
            ."9999,Bad type,,widget,,,\n"
            ."9998,Orphan,,asset,,,NOPE\n"
            ."1900,Accum. depreciation,,asset,credit,,\n";

        $response = $this->actingAs($owner)->post(route('app.accounts.import.store'), ['file' => $this->csv($body)]);
        $response->assertRedirect(route('app.accounts.import'));
        $result = session('import_result');

        $this->assertSame(4, $result['imported']);
        $this->assertCount(3, $result['errors']);

        $noor = Account::where('company_id', $company->id)->where('code', '2000-010')->first();
        $this->assertSame('credit', $noor->normal_balance, 'defaults to the type\'s natural side');
        $this->assertSame(Account::where('company_id', $company->id)->where('code', '2000')->value('id'), $noor->parent_account_id);
        $this->assertSame($noor->id, Account::where('code', '2000-011')->value('parent_account_id'), 'a parent defined earlier in the file works');
        $this->assertSame('expense', Account::where('code', '5400')->value('type'));
        $this->assertTrue((bool) Account::where('code', '1900')->first()->is_contra);
        $this->assertSame(1, Account::where('company_id', $company->id)->where('code', '1000')->count(), 'the duplicate was skipped');
    }

    public function test_the_screens_load(): void
    {
        [, $owner] = $this->setUpUser();
        $this->actingAs($owner)->get(route('app.accounts.import'))->assertOk()->assertSee('Import chart of accounts');
        $this->actingAs($owner)->get(route('app.accounts.import.template'))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }
}
