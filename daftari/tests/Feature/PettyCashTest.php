<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PettyCashCount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PettyCashTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'PC Co.', 'slug' => 'pc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main bank', 'type' => 'bank', 'opening_balance' => 10000, 'is_active' => true]);
        $tin = BankAccount::create(['company_id' => $company->id, 'name' => 'Petty tin', 'type' => 'cash', 'opening_balance' => 0, 'is_active' => true]);

        return [$company, $owner, $bank, $tin];
    }

    public function test_set_float_then_replenish_tops_up_to_the_float(): void
    {
        [$company, $owner, $bank, $tin] = $this->setUpAll();
        $this->actingAs($owner);
        $this->post(route('app.petty-cash.float'), ['bank_account_id' => $tin->id, 'imprest_amount' => '1000'])->assertSessionHasNoErrors();
        $this->assertSame('1000.00', (string) $tin->fresh()->imprest_amount);

        $this->post(route('app.petty-cash.replenish', $tin), ['from_bank_account_id' => $bank->id, 'date' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(1000.0, $tin->fresh()->currentBalance(), 0.01);

        // Full float: nothing more to replenish.
        $this->post(route('app.petty-cash.replenish', $tin), ['from_bank_account_id' => $bank->id, 'date' => now()->toDateString()])->assertSessionHasErrors('replenish');
        $this->get(route('app.petty-cash.index'))->assertOk()->assertSee('Petty tin');
    }

    public function test_count_posts_a_shortage_to_expense_and_an_overage_to_income(): void
    {
        [$company, $owner, $bank, $tin] = $this->setUpAll();
        $this->actingAs($owner);
        $this->post(route('app.petty-cash.float'), ['bank_account_id' => $tin->id, 'imprest_amount' => '1000']);
        $this->post(route('app.petty-cash.replenish', $tin), ['from_bank_account_id' => $bank->id, 'date' => now()->toDateString()]);

        $this->post(route('app.petty-cash.count', $tin), ['counted_amount' => '970', 'counted_on' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(970.0, $tin->fresh()->currentBalance(), 0.01);
        $this->assertSame('-30.00', (string) PettyCashCount::firstOrFail()->difference);

        $this->post(route('app.petty-cash.count', $tin), ['counted_amount' => '975', 'counted_on' => now()->toDateString()]);
        $this->assertEqualsWithDelta(975.0, $tin->fresh()->currentBalance(), 0.01);

        // A matching count posts nothing.
        $before = JournalEntry::count();
        $this->post(route('app.petty-cash.count', $tin), ['counted_amount' => '975', 'counted_on' => now()->toDateString()]);
        $this->assertSame($before, JournalEntry::count());
        $this->assertSame(3, PettyCashCount::count());
    }

    public function test_locked_period_blocks_the_count_difference_and_records_nothing(): void
    {
        [$company, $owner, $bank, $tin] = $this->setUpAll();
        $this->actingAs($owner);
        $this->post(route('app.petty-cash.float'), ['bank_account_id' => $tin->id, 'imprest_amount' => '1000']);
        $this->post(route('app.petty-cash.replenish', $tin), ['from_bank_account_id' => $bank->id, 'date' => now()->toDateString()]);
        $company->update(['accounting_lock_date' => now()->addDay()->toDateString()]);
        $this->actingAs($owner->fresh());

        $this->post(route('app.petty-cash.count', $tin), ['counted_amount' => '900', 'counted_on' => now()->toDateString()])->assertSessionHasErrors('count');
        $this->assertSame(0, PettyCashCount::count());
    }

    public function test_float_can_be_removed(): void
    {
        [$company, $owner, $bank, $tin] = $this->setUpAll();
        $this->actingAs($owner);
        $this->post(route('app.petty-cash.float'), ['bank_account_id' => $tin->id, 'imprest_amount' => '500']);
        $this->post(route('app.petty-cash.float'), ['bank_account_id' => $tin->id, 'imprest_amount' => '']);
        $this->assertNull($tin->fresh()->imprest_amount);
    }
}
