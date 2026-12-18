<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankTransferFeeTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(string $toType = 'bank'): array
    {
        $company = Company::create(['name' => 'Fee Co.', 'slug' => 'fee-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $from = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 1000, 'is_active' => true]);
        $to = BankAccount::create(['company_id' => $company->id, 'name' => 'Second', 'type' => $toType, 'opening_balance' => 0, 'is_active' => true]);
        $this->actingAs($owner);

        return [$company, $from, $to];
    }

    private function transfer(BankAccount $from, BankAccount $to, array $extra = [])
    {
        return $this->post(route('app.bank-transfers.store'), $extra + [
            'from_bank_account_id' => $from->id, 'to_bank_account_id' => $to->id, 'amount' => 200, 'date' => '2026-03-01',
        ]);
    }

    public function test_a_fee_is_booked_as_an_expense_and_taken_from_the_sending_account(): void
    {
        [$company, $from, $to] = $this->setUpAll('cash');
        $this->transfer($from, $to, ['fee_amount' => 5.75])->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(1000 - 200 - 5.75, $from->fresh()->currentBalance(), 0.005);
        $this->assertEqualsWithDelta(200, $to->fresh()->currentBalance(), 0.005);

        $entry = JournalEntry::where('source_type', 'bank_transfer')->with('lines')->firstOrFail();
        $this->assertEqualsWithDelta((float) $entry->lines->sum('debit'), (float) $entry->lines->sum('credit'), 0.005);
        $this->assertEqualsWithDelta(5.75, (float) $entry->lines->where('memo', 'Bank transfer fee')->sum('debit'), 0.005);
    }

    public function test_a_transfer_without_a_fee_is_unchanged(): void
    {
        [, $from, $to] = $this->setUpAll('cash');
        $this->transfer($from, $to)->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(800, $from->fresh()->currentBalance(), 0.005);
        $this->assertEqualsWithDelta(200, $to->fresh()->currentBalance(), 0.005);
        $this->assertCount(2, JournalEntry::where('source_type', 'bank_transfer')->firstOrFail()->lines);
    }

    public function test_a_bank_to_bank_transfer_moves_both_balances_and_the_fee_comes_on_top(): void
    {
        [, $from, $to] = $this->setUpAll('bank');
        $this->transfer($from, $to)->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(800, $from->fresh()->currentBalance(), 0.005);
        $this->assertEqualsWithDelta(200, $to->fresh()->currentBalance(), 0.005);

        $this->transfer($from, $to, ['fee_amount' => 3])->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(800 - 203, $from->fresh()->currentBalance(), 0.005);
        $this->assertEqualsWithDelta(400, $to->fresh()->currentBalance(), 0.005);
    }

    public function test_voiding_a_bank_to_bank_transfer_puts_the_balances_back(): void
    {
        [, $from, $to] = $this->setUpAll('bank');
        $this->transfer($from, $to)->assertSessionDoesntHaveErrors();
        $t = BankTransfer::firstOrFail();

        $this->post(route('app.bank-transfers.void', $t))->assertSessionDoesntHaveErrors();

        $this->assertEqualsWithDelta(1000, $from->fresh()->currentBalance(), 0.005);
        $this->assertEqualsWithDelta(0, $to->fresh()->currentBalance(), 0.005);
    }

    public function test_a_same_type_transfer_to_a_personal_account_still_posts_nothing(): void
    {
        [$company, $from] = $this->setUpAll('bank');
        $personal = BankAccount::create(['company_id' => $company->id, 'name' => 'Owner bank', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true, 'is_personal' => true]);

        $this->transfer($from, $personal)->assertSessionDoesntHaveErrors();

        $this->assertSame(0, JournalEntry::where('source_type', 'bank_transfer')->count());
    }

    public function test_the_backfill_command_posts_old_transfers_once_and_only_when_applied(): void
    {
        [$company, $from, $to] = $this->setUpAll('bank');
        $old = BankTransfer::create(['company_id' => $company->id, 'from_bank_account_id' => $from->id, 'to_bank_account_id' => $to->id, 'amount' => 300, 'date' => '2026-01-05', 'status' => 'issued']);

        $this->artisan('bank:post-missing-transfers')->assertSuccessful();
        $this->assertSame(0, JournalEntry::where('source_type', 'bank_transfer')->count());

        $this->artisan('bank:post-missing-transfers', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, JournalEntry::where('source_type', 'bank_transfer')->where('source_id', $old->id)->count());
        $this->assertEqualsWithDelta(700, $from->fresh()->currentBalance(), 0.005);
        $this->assertEqualsWithDelta(300, $to->fresh()->currentBalance(), 0.005);

        $this->artisan('bank:post-missing-transfers', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, JournalEntry::where('source_type', 'bank_transfer')->where('source_id', $old->id)->count());
    }

    public function test_editing_the_fee_rebuilds_the_entry_and_voiding_reverses_it(): void
    {
        [, $from, $to] = $this->setUpAll('cash');
        $this->transfer($from, $to, ['fee_amount' => 5])->assertSessionDoesntHaveErrors();
        $transfer = BankTransfer::firstOrFail();

        $this->put(route('app.bank-transfers.update', $transfer), [
            'from_bank_account_id' => $from->id, 'to_bank_account_id' => $to->id, 'amount' => 200, 'fee_amount' => 8, 'date' => '2026-03-01',
        ])->assertSessionDoesntHaveErrors();
        $this->assertEqualsWithDelta(1000 - 208, $from->fresh()->currentBalance(), 0.005);

        $this->post(route('app.bank-transfers.void', $transfer))->assertSessionDoesntHaveErrors();
        $this->assertEqualsWithDelta(1000, $from->fresh()->currentBalance(), 0.005);
        $this->assertEqualsWithDelta(0, $to->fresh()->currentBalance(), 0.005);
    }

    public function test_a_negative_fee_is_refused(): void
    {
        [, $from, $to] = $this->setUpAll('cash');
        $this->transfer($from, $to, ['fee_amount' => -1])->assertSessionHasErrors('fee_amount');
        $this->assertSame(0, BankTransfer::count());
    }

    public function test_the_form_and_the_detail_page_show_the_fee(): void
    {
        [, $from, $to] = $this->setUpAll('cash');
        $this->get(route('app.bank-transfers.create'))->assertOk()->assertSee('name="fee_amount"', false);

        $this->transfer($from, $to, ['fee_amount' => 4.5]);
        $this->get(route('app.bank-transfers.show', BankTransfer::firstOrFail()))->assertOk()->assertSee('Bank fee');
    }

    public function test_the_fee_counts_toward_the_amount_that_has_to_match_the_bank_statement(): void
    {
        [$company, $from, $to] = $this->setUpAll('cash');
        $this->transfer($from, $to, ['fee_amount' => 5])->assertSessionDoesntHaveErrors();

        $rows = app(\App\Services\Reports\FinancialReportService::class)->unclearedBankItems($from, now()->addDay());
        $row = collect($rows)->firstWhere('type', 'bank_transfer');
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(-205, (float) $row['amount'], 0.005);
    }
}
