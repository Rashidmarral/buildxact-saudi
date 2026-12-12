<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CreditNoteController::void() and DebitNoteController::void() reversed
 * the ledger entry and flipped the status, but never wrote an AuditLog
 * entry either way — every other void/cancel action in the app does
 * (bill.void, invoice.cancel, purchase_order.void).
 */
class CreditDebitNoteVoidAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompanyAndInvoice(): array
    {
        $company = Company::create(['name' => 'Void Audit Co.', 'slug' => 'void-audit-note-'.uniqid()]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $client = Client::create(['company_id' => $company->id, 'name' => 'Client']);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1',
            'issue_date' => now(), 'due_date' => now()->addDays(30), 'status' => 'sent', 'currency' => 'SAR',
        ]);

        return [$company, $owner, $client, $invoice];
    }

    public function test_voiding_a_credit_note_writes_an_audit_log_entry(): void
    {
        [$company, $owner, $client, $invoice] = $this->makeCompanyAndInvoice();
        $creditNote = CreditNote::create([
            'company_id' => $company->id, 'invoice_id' => $invoice->id, 'client_id' => $client->id,
            'credit_note_number' => 'CN-1', 'issue_date' => now(), 'status' => 'issued', 'currency' => 'SAR',
            'subtotal' => 100, 'vat_total' => 15, 'total' => 115,
        ]);

        $this->actingAs($owner)->post(route('app.credit-notes.void', $creditNote))->assertSessionDoesntHaveErrors();

        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'credit_note.void')->where('description', 'like', '%CN-1%')->exists());
    }

    public function test_voiding_a_debit_note_writes_an_audit_log_entry(): void
    {
        [$company, $owner, $client, $invoice] = $this->makeCompanyAndInvoice();
        $debitNote = DebitNote::create([
            'company_id' => $company->id, 'invoice_id' => $invoice->id, 'client_id' => $client->id,
            'debit_note_number' => 'DN-1', 'issue_date' => now(), 'status' => 'issued', 'currency' => 'SAR',
            'subtotal' => 200, 'vat_total' => 30, 'total' => 230,
        ]);

        $this->actingAs($owner)->post(route('app.debit-notes.void', $debitNote))->assertSessionDoesntHaveErrors();

        $this->assertTrue(AuditLog::where('company_id', $company->id)->where('action', 'debit_note.void')->where('description', 'like', '%DN-1%')->exists());
    }
}
