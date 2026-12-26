<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\BankTransferReceipt;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\ReceiptVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankDepositTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompany(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $cash = BankAccount::create(['company_id' => $company->id, 'name' => 'Till', 'type' => 'cash', 'currency' => 'SAR', 'is_active' => true]);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        return [$company, $owner, $cash, $bank];
    }

    private function receipt(Company $company, BankAccount $account, string $number, float $amount, array $extra = []): ReceiptVoucher
    {
        return ReceiptVoucher::create($extra + [
            'company_id' => $company->id, 'bank_account_id' => $account->id, 'party_type' => 'manual', 'voucher_number' => $number,
            'date' => now()->toDateString(), 'payer_name' => 'Walk-in', 'amount' => $amount, 'method' => 'cash', 'status' => 'issued',
        ]);
    }

    public function test_deposit_makes_one_transfer_for_the_total_and_links_the_receipts(): void
    {
        [$company, $owner, $cash, $bank] = $this->setupCompany();
        $r1 = $this->receipt($company, $cash, 'RV-1', 300);
        $r2 = $this->receipt($company, $cash, 'RV-2', 450.50);

        $this->actingAs($owner)->get(route('app.bank-deposits.create', ['from' => $cash->id]))->assertOk()->assertSee('RV-1')->assertSee('RV-2');

        $this->actingAs($owner)->post(route('app.bank-deposits.store'), [
            'from_bank_account_id' => $cash->id, 'to_bank_account_id' => $bank->id, 'date' => now()->toDateString(),
            'slip_reference' => 'SLIP-77', 'receipt_ids' => [$r1->id, $r2->id],
        ])->assertSessionDoesntHaveErrors()->assertRedirect();

        $transfer = BankTransfer::first();
        $this->assertSame(750.5, (float) $transfer->amount);
        $this->assertSame('issued', $transfer->status);
        $this->assertStringContainsString('SLIP-77', $transfer->notes);
        $this->assertSame(2, BankTransferReceipt::where('bank_transfer_id', $transfer->id)->count());

        // One ledger entry moving the total from the till to the bank.
        $entry = JournalEntry::where('source_type', 'bank_transfer')->where('source_id', $transfer->id)->first();
        $this->assertNotNull($entry);
        $this->assertSame(750.5, round((float) $entry->lines()->sum('debit'), 2));

        // They no longer show as waiting.
        $this->actingAs($owner)->get(route('app.bank-deposits.create', ['from' => $cash->id]))->assertSee('Nothing is waiting');
        $this->actingAs($owner)->get(route('app.bank-transfers.show', $transfer))->assertOk()->assertSee('Receipts on this deposit')->assertSee('RV-2');
    }

    public function test_a_receipt_cannot_be_deposited_twice_or_come_from_another_account_or_be_an_uncleared_cheque(): void
    {
        [$company, $owner, $cash, $bank] = $this->setupCompany();
        $other = BankAccount::create(['company_id' => $company->id, 'name' => 'Safe', 'type' => 'cash', 'currency' => 'SAR', 'is_active' => true]);
        $ok = $this->receipt($company, $cash, 'RV-1', 100);
        $elsewhere = $this->receipt($company, $other, 'RV-2', 100);
        $pdc = $this->receipt($company, $cash, 'RV-3', 100, ['method' => 'cheque', 'cheque_number' => '555']);

        $post = fn (array $ids) => $this->actingAs($owner)->post(route('app.bank-deposits.store'), ['from_bank_account_id' => $cash->id, 'to_bank_account_id' => $bank->id, 'date' => now()->toDateString(), 'receipt_ids' => $ids]);

        $post([$elsewhere->id])->assertSessionHasErrors('receipt_ids');
        $post([$pdc->id])->assertSessionHasErrors('receipt_ids');
        $post([$ok->id])->assertSessionDoesntHaveErrors();
        $post([$ok->id])->assertSessionHasErrors('receipt_ids');
        $this->assertSame(1, BankTransfer::count());
    }

    public function test_voiding_the_deposit_frees_the_receipts_and_a_deposited_receipt_cannot_be_voided_or_edited_around(): void
    {
        [$company, $owner, $cash, $bank] = $this->setupCompany();
        $r = $this->receipt($company, $cash, 'RV-1', 100);
        $this->actingAs($owner)->post(route('app.bank-deposits.store'), ['from_bank_account_id' => $cash->id, 'to_bank_account_id' => $bank->id, 'date' => now()->toDateString(), 'receipt_ids' => [$r->id]]);
        $transfer = BankTransfer::first();

        $this->actingAs($owner)->post(route('app.receipt-vouchers.void', $r))->assertSessionHas('status');
        $this->assertSame('issued', $r->fresh()->status);

        $this->actingAs($owner)->get(route('app.bank-transfers.edit', $transfer))->assertRedirect(route('app.bank-transfers.show', $transfer));

        $this->actingAs($owner)->post(route('app.bank-transfers.void', $transfer));
        $this->assertSame('void', $transfer->fresh()->status);
        $this->assertSame(0, BankTransferReceipt::count());
        $this->actingAs($owner)->get(route('app.bank-deposits.create', ['from' => $cash->id]))->assertSee('RV-1');
    }

    public function test_other_companies_accounts_are_not_found(): void
    {
        [$company, $owner, $cash, $bank] = $this->setupCompany();
        [$other, , $otherCash] = $this->setupCompany();
        $theirs = $this->receipt($other, $otherCash, 'RV-9', 50);

        $this->actingAs($owner)->post(route('app.bank-deposits.store'), ['from_bank_account_id' => $otherCash->id, 'to_bank_account_id' => $bank->id, 'date' => now()->toDateString(), 'receipt_ids' => [$theirs->id]])->assertNotFound();
    }
}
