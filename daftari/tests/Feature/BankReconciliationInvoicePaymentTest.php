<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * "that 1 halala difference is coming with my bank sheet" — an Invoice
 * Payment tagged to a bank account is just as real a bank movement as a
 * Receipt Voucher, Payment Voucher, Bank Transfer, or directly-paid
 * Expense (all already matchable candidates here), but it was missing
 * from BankStatementLine::MATCHABLE_TYPES entirely — it could never be
 * matched at all, exact amount or not, leaving its statement line stuck
 * unreconciled forever.
 */
class BankReconciliationInvoicePaymentTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): array
    {
        $company = Company::create(['name' => 'Reconcile Co.', 'slug' => 'reconcile-'.uniqid()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $bankAccount = BankAccount::create(['company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);

        return [$owner, $bankAccount];
    }

    private function makeInvoicePayment($owner, BankAccount $bankAccount, float $amount, string $paidAt): InvoicePayment
    {
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Al Jeul Trading']);
        $invoice = Invoice::create([
            'company_id' => $owner->company_id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'type' => 'standard', 'status' => 'sent', 'issue_date' => now()->subDays(15)->toDateString(),
            'currency' => 'SAR', 'total' => $amount,
        ]);

        return $invoice->invoicePayments()->create(['amount' => $amount, 'paid_at' => $paidAt, 'bank_account_id' => $bankAccount->id]);
    }

    public function test_an_invoice_payment_auto_matches_a_statement_line_by_exact_amount(): void
    {
        [$owner, $bankAccount] = $this->makeOwner();
        $this->makeInvoicePayment($owner, $bankAccount, 1150, '2026-06-10');

        $reconciliation = BankReconciliation::create([
            'company_id' => $owner->company_id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-06-30', 'statement_ending_balance' => 1150, 'status' => 'in_progress',
        ]);

        $csv = "date,description,amount\n2026-06-11,Client transfer,1150\n";
        $file = UploadedFile::fake()->createWithContent('statement.csv', $csv);

        $this->actingAs($owner)->post(route('app.bank-reconciliations.import', $reconciliation), ['file' => $file])
            ->assertSessionDoesntHaveErrors();

        $line = BankStatementLine::first();
        $this->assertSame('invoice_payment', $line->matched_type);
    }

    public function test_an_invoice_payment_is_offered_as_a_manual_match_candidate_even_off_by_a_halala(): void
    {
        [$owner, $bankAccount] = $this->makeOwner();
        $payment = $this->makeInvoicePayment($owner, $bankAccount, 1150, '2026-06-10');

        $reconciliation = BankReconciliation::create([
            'company_id' => $owner->company_id, 'bank_account_id' => $bankAccount->id,
            'statement_date' => '2026-06-30', 'statement_ending_balance' => 1149.99, 'status' => 'in_progress',
        ]);

        // 1 halala short of the recorded payment — never auto-matches
        // (autoMatch() requires an exact amount), but must still be
        // offered as a manual match candidate rather than being invisible.
        $csv = "date,description,amount\n2026-06-11,Client transfer,1149.99\n";
        $file = UploadedFile::fake()->createWithContent('statement.csv', $csv);

        $this->actingAs($owner)->post(route('app.bank-reconciliations.import', $reconciliation), ['file' => $file])
            ->assertSessionDoesntHaveErrors();

        $line = BankStatementLine::first();
        $this->assertNull($line->matched_type, 'A 1-halala-off amount must not auto-match.');

        $response = $this->actingAs($owner)->get(route('app.bank-reconciliations.show', $reconciliation));
        $response->assertOk();
        $response->assertSee('invoice_payment:'.$payment->id, false);

        $this->actingAs($owner)->post(route('app.bank-statement-lines.match', $line), [
            'matched_type' => 'invoice_payment', 'matched_id' => $payment->id,
        ])->assertSessionDoesntHaveErrors();

        $this->assertSame('invoice_payment', $line->fresh()->matched_type);
    }
}
