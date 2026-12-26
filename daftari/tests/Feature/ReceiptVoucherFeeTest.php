<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\ReceiptVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceiptVoucherFeeTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'SAB', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        return [$company, $owner, $bank];
    }

    private function payload(BankAccount $bank, array $extra = []): array
    {
        return $extra + ['party_type' => 'manual', 'payer_name' => 'Walk-in', 'bank_account_id' => $bank->id,
            'date' => now()->toDateString(), 'amount' => 1000, 'method' => 'bank_transfer'];
    }

    public function test_fee_reduces_the_bank_deposit_and_is_expensed(): void
    {
        [$company, $owner, $bank] = $this->setUpCompany();

        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($bank, ['fee_amount' => 12.5]))
            ->assertSessionDoesntHaveErrors();

        $voucher = ReceiptVoucher::firstOrFail();
        $entry = JournalEntry::where('source_type', 'receipt_voucher')->where('source_id', $voucher->id)->firstOrFail();
        $feeAccount = AccountMapping::resolve($company->id, 'CARD_PROCESSING_FEE_EXPENSE');

        $this->assertEqualsWithDelta(1000.0, (float) $entry->lines->sum('debit'), 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $entry->lines->sum('credit'), 0.001);
        $this->assertEqualsWithDelta(12.5, (float) $entry->lines->where('account_id', $feeAccount->id)->sum('debit'), 0.001);
        $this->assertEqualsWithDelta(987.5, (float) $entry->lines->where('account_id', $bank->fresh()->account_id)->sum('debit'), 0.001);
    }

    public function test_no_fee_is_unchanged_and_bad_fees_are_refused(): void
    {
        [$company, $owner, $bank] = $this->setUpCompany();

        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($bank))->assertSessionDoesntHaveErrors();
        $entry = JournalEntry::where('source_type', 'receipt_voucher')->firstOrFail();
        $this->assertCount(2, $entry->lines);

        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($bank, ['fee_amount' => 1000]))->assertSessionHasErrors('fee_amount');
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($bank, [
            'fee_amount' => 5, 'method' => 'cheque', 'cheque_number' => 'C1', 'cheque_date' => now()->addDays(5)->toDateString(),
        ]))->assertSessionHasErrors('fee_amount');
        $this->assertSame(1, ReceiptVoucher::count());
    }

    public function test_editing_the_fee_reposts_the_entry(): void
    {
        [$company, $owner, $bank] = $this->setUpCompany();
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), $this->payload($bank));
        $voucher = ReceiptVoucher::firstOrFail();

        $this->actingAs($owner)->put(route('app.receipt-vouchers.update', $voucher), $this->payload($bank, ['fee_amount' => 4]))
            ->assertSessionDoesntHaveErrors();

        $entries = JournalEntry::where('source_type', 'receipt_voucher')->where('source_id', $voucher->id)->get();
        $this->assertCount(1, $entries);
        $this->assertCount(3, $entries->first()->lines);
    }
}
