<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\User;
use App\Models\JournalEntry;
use App\Services\Reports\FinancialRatiosService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class FinancialRatiosTest extends TestCase
{
    use RefreshDatabase;

    private function company(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    public function test_empty_books_give_null_ratios_not_errors(): void
    {
        [$company, $owner] = $this->company();
        $d = app(FinancialRatiosService::class)->compute($company, Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));

        $this->assertNull($d['groups']['liquidity']['current_ratio']);
        $this->assertNull($d['groups']['profitability']['net_margin']);
        $this->assertNull($d['groups']['efficiency']['dso']);
        $this->actingAs($owner)->get(route('app.reports.financial-ratios'))->assertOk()->assertSee('Financial Ratios');
    }

    public function test_ratios_follow_the_ledger(): void
    {
        [$company, $owner] = $this->company();
        $post = function (array $lines) use ($company) {
            $je = JournalEntry::create(['company_id' => $company->id, 'entry_number' => $company->nextJournalNumber(), 'entry_date' => '2026-06-01', 'description' => 't', 'source_type' => 'manual']);
            foreach ($lines as [$code, $dr, $cr]) {
                $a = Account::where('company_id', $company->id)->where('code', $code)->firstOrFail();
                $je->lines()->create(['account_id' => $a->id, 'debit' => $dr, 'credit' => $cr]);
            }
        };
        // Owner puts in 1000 cash; sells 400 on credit (cost 100); owes a supplier 200 for stock.
        $post([['1000', 1000, 0], ['3000', 0, 1000]]);
        $post([['1200', 400, 0], ['4000', 0, 400]]);
        $post([['5000', 100, 0], ['2000', 0, 100]]);
        $post([['1400', 200, 0], ['2000', 0, 200]]);

        $d = app(FinancialRatiosService::class)->compute($company, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30'));

        $this->assertSame(1000.0, $d['figures']['cash']);
        $this->assertSame(400.0, $d['figures']['receivables']);
        $this->assertSame(75.0, $d['groups']['profitability']['gross_margin']); // (400-100)/400
        // current assets 1000+400+200 = 1600 against payables 300
        $this->assertEquals(5.33, $d['groups']['liquidity']['current_ratio']);
        $this->assertEquals(4.67, $d['groups']['liquidity']['quick_ratio']); // (1000+400)/300
        $this->assertEquals(1.0, $d['groups']['efficiency']['dso'] > 0 ? 1.0 : 0.0);
    }
}
