<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\ReceiptVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BankReconciliationController::match() used to save matched_type/
 * matched_id straight from the request with no check that the pair was
 * actually a real, unmatched candidate for this reconciliation's own bank
 * account. Two of the seven MATCHABLE_TYPES — InvoicePayment and
 * JournalEntryLine — have no company_id/BelongsToCompany scoping of their
 * own at all (they're only reachable through a parent Invoice/JournalEntry),
 * so a crafted request could match a line to another company's record
 * outright; even for the five properly-scoped types, nothing stopped
 * matching to a real voucher that belongs to a different bank account, or
 * to one already matched elsewhere. match() now requires the submitted
 * pair to appear in the same scoped candidate list the UI's dropdown is
 * built from.
 */
class BankReconciliationMatchScopingTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(string $companyName = 'Reconcile Co.'): array
    {
        $company = Company::create(['name' => $companyName, 'slug' => \Illuminate\Support\Str::slug($companyName).'-'.uniqid()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        return [$owner, $bankAccount];
    }

    private function makeReconciliation($owner, BankAccount $bankAccount): BankReconciliation
    {
        return BankReconciliation::create([
            'company_id' => $owner->company_id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-06-30', 'statement_ending_balance' => 0, 'status' => 'in_progress',
        ]);
    }

    private function makeInvoicePayment($owner, BankAccount $bankAccount, float $amount = 1150): InvoicePayment
    {
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Al Jeul Trading']);
        $invoice = Invoice::create([
            'company_id' => $owner->company_id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'type' => 'standard', 'status' => 'sent', 'issue_date' => now()->subDays(15)->toDateString(),
            'currency' => 'SAR', 'total' => $amount,
        ]);

        return $invoice->invoicePayments()->create(['amount' => $amount, 'paid_at' => '2026-06-10', 'bank_account_id' => $bankAccount->id]);
    }

    public function test_matching_to_another_companys_invoice_payment_is_rejected(): void
    {
        [$ownerA, $bankAccountA] = $this->makeOwner('Company A');
        [$ownerB, $bankAccountB] = $this->makeOwner('Company B');
        $foreignPayment = $this->makeInvoicePayment($ownerB, $bankAccountB, 1150);

        $reconciliation = $this->makeReconciliation($ownerA, $bankAccountA);
        $line = $reconciliation->lines()->create(['company_id' => $ownerA->company_id, 'date' => '2026-06-11', 'description' => 'Transfer', 'amount' => 1150]);

        $response = $this->actingAs($ownerA)->post(route('app.bank-statement-lines.match', $line), [
            'matched_type' => 'invoice_payment', 'matched_id' => $foreignPayment->id,
        ]);

        $response->assertStatus(422);
        $this->assertNull($line->fresh()->matched_type);
    }

    public function test_matching_to_another_companys_journal_entry_line_is_rejected(): void
    {
        [$ownerA, $bankAccountA] = $this->makeOwner('Company A');
        [$ownerB, $bankAccountB] = $this->makeOwner('Company B');

        $glAccountB = \App\Models\Account::create([
            'company_id' => $ownerB->company_id, 'code' => '1001', 'name' => 'Bank', 'type' => 'asset',
            'normal_balance' => 'debit', 'is_active' => true,
        ]);
        $bankAccountB->update(['account_id' => $glAccountB->id]);
        $entry = \App\Models\JournalEntry::create([
            'company_id' => $ownerB->company_id, 'entry_number' => 'JE-1', 'entry_date' => '2026-06-11',
            'description' => 'Bank fee', 'source_type' => 'manual',
        ]);
        $foreignLine = $entry->lines()->create(['account_id' => $glAccountB->id, 'debit' => 50, 'credit' => 0]);

        $reconciliation = $this->makeReconciliation($ownerA, $bankAccountA);
        $line = $reconciliation->lines()->create(['company_id' => $ownerA->company_id, 'date' => '2026-06-11', 'description' => 'Fee', 'amount' => 50]);

        $response = $this->actingAs($ownerA)->post(route('app.bank-statement-lines.match', $line), [
            'matched_type' => 'journal_entry_line', 'matched_id' => $foreignLine->id,
        ]);

        $response->assertStatus(422);
        $this->assertNull($line->fresh()->matched_type);
    }

    public function test_matching_to_a_voucher_from_a_different_bank_account_is_rejected(): void
    {
        [$owner, $bankAccount] = $this->makeOwner();
        $otherBankAccount = BankAccount::create(['company_id' => $owner->company_id, 'name' => 'Other Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $voucher = ReceiptVoucher::create([
            'company_id' => $owner->company_id, 'bank_account_id' => $otherBankAccount->id, 'party_type' => 'other',
            'voucher_number' => 'RV-1', 'date' => '2026-06-05', 'payer_name' => 'Payer', 'amount' => 500, 'status' => 'issued',
        ]);

        $reconciliation = $this->makeReconciliation($owner, $bankAccount);
        $line = $reconciliation->lines()->create(['company_id' => $owner->company_id, 'date' => '2026-06-05', 'description' => 'Deposit', 'amount' => 500]);

        $response = $this->actingAs($owner)->post(route('app.bank-statement-lines.match', $line), [
            'matched_type' => 'receipt_voucher', 'matched_id' => $voucher->id,
        ]);

        $response->assertStatus(422);
        $this->assertNull($line->fresh()->matched_type);
    }

    public function test_matching_to_a_voucher_already_matched_to_another_line_is_rejected(): void
    {
        [$owner, $bankAccount] = $this->makeOwner();
        $voucher = ReceiptVoucher::create([
            'company_id' => $owner->company_id, 'bank_account_id' => $bankAccount->id, 'party_type' => 'other',
            'voucher_number' => 'RV-1', 'date' => '2026-06-05', 'payer_name' => 'Payer', 'amount' => 500, 'status' => 'issued',
        ]);
        $reconciliation = $this->makeReconciliation($owner, $bankAccount);
        $alreadyMatchedLine = $reconciliation->lines()->create([
            'company_id' => $owner->company_id, 'date' => '2026-06-05', 'description' => 'Deposit', 'amount' => 500,
            'matched_type' => 'receipt_voucher', 'matched_id' => $voucher->id,
        ]);
        $secondLine = $reconciliation->lines()->create(['company_id' => $owner->company_id, 'date' => '2026-06-06', 'description' => 'Duplicate?', 'amount' => 500]);

        $response = $this->actingAs($owner)->post(route('app.bank-statement-lines.match', $secondLine), [
            'matched_type' => 'receipt_voucher', 'matched_id' => $voucher->id,
        ]);

        $response->assertStatus(422);
        $this->assertNull($secondLine->fresh()->matched_type);
        $this->assertSame('receipt_voucher', $alreadyMatchedLine->fresh()->matched_type);
    }

    public function test_matching_to_a_genuine_candidate_still_works(): void
    {
        [$owner, $bankAccount] = $this->makeOwner();
        $voucher = ReceiptVoucher::create([
            'company_id' => $owner->company_id, 'bank_account_id' => $bankAccount->id, 'party_type' => 'other',
            'voucher_number' => 'RV-1', 'date' => '2026-06-05', 'payer_name' => 'Payer', 'amount' => 500, 'status' => 'issued',
        ]);
        $reconciliation = $this->makeReconciliation($owner, $bankAccount);
        $line = $reconciliation->lines()->create(['company_id' => $owner->company_id, 'date' => '2026-06-05', 'description' => 'Deposit', 'amount' => 500]);

        $response = $this->actingAs($owner)->post(route('app.bank-statement-lines.match', $line), [
            'matched_type' => 'receipt_voucher', 'matched_id' => $voucher->id,
        ]);

        $response->assertSessionDoesntHaveErrors();
        $this->assertSame('receipt_voucher', $line->fresh()->matched_type);
    }
}
