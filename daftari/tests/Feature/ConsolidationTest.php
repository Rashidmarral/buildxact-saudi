<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\CompanyGroup;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsolidationTest extends TestCase
{
    use RefreshDatabase;

    private function companyWithBooks(string $name, float $sales, float $expenses, string $currency = 'SAR'): array
    {
        $company = Company::create(['name' => $name, 'slug' => 's-'.uniqid(), 'status' => 'active', 'currency' => $currency]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);
        $acct = fn (string $code) => Account::where('company_id', $company->id)->where('code', $code)->firstOrFail();
        $ledger = app(LedgerPostingService::class);
        $revenue = Account::create(['company_id' => $company->id, 'code' => '4999', 'name' => 'Sales X', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true]);
        $expense = Account::create(['company_id' => $company->id, 'code' => '5999', 'name' => 'Cost X', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true]);
        $cash = $acct('1000');

        $ledger->postManual($company, 'sales', now()->subDays(5), [['account_id' => $cash->id, 'debit' => $sales], ['account_id' => $revenue->id, 'credit' => $sales]]);
        if ($expenses > 0) {
            $ledger->postManual($company, 'costs', now()->subDays(4), [['account_id' => $expense->id, 'debit' => $expenses], ['account_id' => $cash->id, 'credit' => $expenses]]);
        }

        return [$company, $owner];
    }

    public function test_group_lifecycle_and_consolidated_totals(): void
    {
        [$a, $ownerA] = $this->companyWithBooks('Alpha', 1000, 300);
        [$b, $ownerB] = $this->companyWithBooks('Beta', 500, 100);

        $this->actingAs($ownerA)->post(route('app.consolidation.store'), ['name' => 'Holding'])->assertSessionHasNoErrors();
        $group = CompanyGroup::firstOrFail();
        $this->assertSame($group->id, $a->fresh()->company_group_id);

        $this->actingAs($ownerB)->post(route('app.consolidation.join'), ['join_code' => strtolower($group->join_code)])->assertSessionHasNoErrors();
        $this->assertSame($group->id, $b->fresh()->company_group_id);

        $this->actingAs($ownerA)->get(route('app.consolidation.index', ['ic_sales' => 200, 'ic_balances' => 50]))
            ->assertOk()->assertSee('Alpha')->assertSee('Beta')
            ->assertViewHas('report', function ($r) {
                return $r['combined']['revenue'] === 1300.0   // 1500 - 200 eliminated
                    && $r['combined']['expenses'] === 200.0   // 400 - 200
                    && $r['combined']['netIncome'] === 1100.0
                    && $r['combined']['assets'] === 1050.0    // 1100 cash - 50 eliminated
                    && $r['rows'][$r['rows'] ? array_key_first($r['rows']) : 0]['netIncome'] === 700.0;
            });
    }

    public function test_members_cannot_see_the_report_and_wrong_code_fails(): void
    {
        [, $ownerA] = $this->companyWithBooks('Alpha', 100, 10);
        [, $ownerB] = $this->companyWithBooks('Beta', 100, 10);
        $this->actingAs($ownerA)->post(route('app.consolidation.store'), ['name' => 'Holding']);
        $code = CompanyGroup::firstOrFail()->join_code;

        $this->actingAs($ownerB)->post(route('app.consolidation.join'), ['join_code' => 'NOPE'])->assertSessionHasErrors('join_code');
        $this->post(route('app.consolidation.join'), ['join_code' => $code]);
        $this->get(route('app.consolidation.index'))->assertOk()->assertViewHas('report', null);
    }

    public function test_leaving_and_dissolving_and_staff_cannot_manage(): void
    {
        [$a, $ownerA] = $this->companyWithBooks('Alpha', 100, 10);
        [$b, $ownerB] = $this->companyWithBooks('Beta', 100, 10);
        $this->actingAs($ownerA)->post(route('app.consolidation.store'), ['name' => 'Holding']);
        $this->actingAs($ownerB)->post(route('app.consolidation.join'), ['join_code' => CompanyGroup::first()->join_code]);

        $staff = User::factory()->create(['role' => 'staff', 'company_id' => $b->id, 'status' => 'active']);
        $this->actingAs($staff)->post(route('app.consolidation.leave'))->assertForbidden();

        $this->actingAs($ownerB)->post(route('app.consolidation.leave'));
        $this->assertNull($b->fresh()->company_group_id);
        $this->assertSame(1, CompanyGroup::count());

        $this->actingAs($ownerA)->post(route('app.consolidation.leave'));
        $this->assertSame(0, CompanyGroup::count());
        $this->assertNull($a->fresh()->company_group_id);
    }

    public function test_a_company_with_another_currency_is_left_out(): void
    {
        [, $ownerA] = $this->companyWithBooks('Alpha', 100, 10);
        [, $ownerB] = $this->companyWithBooks('Gamma', 900, 0, 'USD');
        $this->actingAs($ownerA)->post(route('app.consolidation.store'), ['name' => 'Holding']);
        $this->actingAs($ownerB)->post(route('app.consolidation.join'), ['join_code' => CompanyGroup::first()->join_code]);

        $this->actingAs($ownerA)->get(route('app.consolidation.index'))->assertOk()->assertSee('left out of the totals')
            ->assertViewHas('report', fn ($r) => $r['combined']['revenue'] === 100.0);
    }
}
