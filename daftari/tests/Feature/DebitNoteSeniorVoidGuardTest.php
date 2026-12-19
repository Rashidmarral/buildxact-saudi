<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\ApprovalChainStep;
use App\Models\Client;
use App\Models\Company;
use App\Models\DebitNote;
use App\Models\DebitNoteItem;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CreditNoteController::void() already requires the most senior invoice
 * approval-chain role to sign off once a company has configured one
 * (InvoiceApprovalChainAndSeniorVoidGuardTest) — DebitNoteController::
 * void() is the exact same class of ZATCA-regulated sales document (type
 * 383, the mirror of credit notes' 381) but never had the equivalent
 * guard, letting any user with ordinary "invoices" module access
 * single-handedly void a debit note even when the company's chain config
 * says that needs senior sign-off.
 */
class DebitNoteSeniorVoidGuardTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(): Company
    {
        $company = Company::create(['name' => 'Chain Debit Note Co.', 'slug' => 'cdnc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);

        return $company;
    }

    private function makeOwner(Company $company): User
    {
        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeRoleHolder(Company $company, Role $role, array $permissions): User
    {
        $modulePermRole = Role::create(['company_id' => $company->id, 'name' => 'Module-'.$role->id, 'slug' => 'module-'.uniqid(), 'permissions' => $permissions]);
        $member = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $member->roles()->attach([$role->id, $modulePermRole->id]);

        return $member;
    }

    private function makeChainRoles(Company $company): array
    {
        return [
            'manager' => Role::create(['company_id' => $company->id, 'name' => 'Manager', 'slug' => 'manager-'.uniqid(), 'permissions' => []]),
            'finance' => Role::create(['company_id' => $company->id, 'name' => 'Finance', 'slug' => 'finance-'.uniqid(), 'permissions' => []]),
        ];
    }

    private function makeInvoiceChain(Company $company, array $roles): void
    {
        ApprovalChainStep::create(['company_id' => $company->id, 'document_type' => 'invoice', 'step_number' => 1, 'role_id' => $roles['manager']->id, 'min_amount' => 500]);
        ApprovalChainStep::create(['company_id' => $company->id, 'document_type' => 'invoice', 'step_number' => 2, 'role_id' => $roles['finance']->id, 'min_amount' => 500]);
    }

    private function makeClient(Company $company): Client
    {
        return Client::create(['company_id' => $company->id, 'name' => 'Big Client LLC']);
    }

    private function makeInvoice(Company $company, Client $client): Invoice
    {
        return Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'type' => 'standard', 'issue_date' => now(), 'due_date' => now()->addDays(30),
            'status' => 'sent', 'currency' => 'SAR', 'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150,
        ]);
    }

    private function issuedDebitNote(Company $company, Invoice $invoice, Client $client): DebitNote
    {
        $debitNote = DebitNote::create([
            'company_id' => $company->id, 'invoice_id' => $invoice->id, 'client_id' => $client->id,
            'debit_note_number' => 'DN-'.uniqid(), 'issue_date' => now()->toDateString(), 'status' => 'issued',
            'subtotal' => 200, 'vat_total' => 30, 'total' => 230, 'currency' => 'SAR',
        ]);
        DebitNoteItem::create(['debit_note_id' => $debitNote->id, 'description' => 'Additional freight', 'quantity' => 1, 'unit_price' => 200, 'vat_rate' => 15, 'vat_amount' => 30, 'line_total' => 230]);

        return $debitNote;
    }

    public function test_voiding_a_debit_note_requires_the_most_senior_chain_role_once_one_is_configured(): void
    {
        $company = $this->makeCompany();
        $roles = $this->makeChainRoles($company);
        $this->makeInvoiceChain($company, $roles);
        $client = $this->makeClient($company);
        $invoice = $this->makeInvoice($company, $client);
        $debitNote = $this->issuedDebitNote($company, $invoice, $client);

        $manager = $this->makeRoleHolder($company, $roles['manager'], ['invoices']);
        $finance = $this->makeRoleHolder($company, $roles['finance'], ['invoices']);

        $this->actingAs($manager)->post(route('app.debit-notes.void', $debitNote))->assertSessionHasErrors('debit_note');
        $this->assertSame('issued', $debitNote->fresh()->status);

        $this->actingAs($finance)->post(route('app.debit-notes.void', $debitNote))->assertSessionDoesntHaveErrors();
        $this->assertSame('void', $debitNote->fresh()->status);
    }

    public function test_voiding_a_debit_note_is_unrestricted_when_no_chain_is_configured(): void
    {
        $company = $this->makeCompany();
        $client = $this->makeClient($company);
        $invoice = $this->makeInvoice($company, $client);
        $debitNote = $this->issuedDebitNote($company, $invoice, $client);

        $staff = User::factory()->create(['role' => 'member', 'company_id' => $company->id, 'status' => 'active']);
        $staff->roles()->attach(Role::create(['company_id' => $company->id, 'name' => 'Staff', 'slug' => 'staff-'.uniqid(), 'permissions' => ['invoices']])->id);

        $this->actingAs($staff)->post(route('app.debit-notes.void', $debitNote))->assertSessionDoesntHaveErrors();
        $this->assertSame('void', $debitNote->fresh()->status);
    }
}
