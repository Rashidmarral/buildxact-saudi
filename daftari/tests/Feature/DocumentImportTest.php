<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\Zatca\ZatcaSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DocumentImportTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Imp Co', 'slug' => 'imp-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function csv(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('f.csv', $body);
    }

    private function importAll(User $owner, string $type, string $body)
    {
        $preview = $this->actingAs($owner)->post(route('app.document-import.preview'), ['type' => $type, 'file' => $this->csv($body)]);
        $preview->assertOk();
        $token = $preview->viewData('token');
        $this->actingAs($owner)->post(route('app.document-import.commit'), ['token' => $token])->assertRedirect();

        return $preview;
    }

    public function test_preview_writes_nothing_and_commit_posts_invoices_to_the_ledger_without_zatca(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Client::create(['company_id' => $company->id, 'name' => 'Acme Trading', 'client_code' => 'C-1']);
        $body = "invoice_number,client,issue_date,due_date,description,quantity,unit_price,vat_rate\nOLD-1,Acme Trading,2026-01-10,2026-02-09,Consulting,2,1500,15\nOLD-1,Acme Trading,2026-01-10,2026-02-09,Travel,1,300,15\nOLD-2,c-1,2026-01-15,,Supplies,10,45.50,15\n";

        $preview = $this->actingAs($owner)->post(route('app.document-import.preview'), ['type' => 'invoices', 'file' => $this->csv($body)])->assertOk();
        $this->assertSame(0, Invoice::count(), 'preview must not save anything');
        $this->assertCount(2, $preview->viewData('docs'));

        $this->actingAs($owner)->post(route('app.document-import.commit'), ['token' => $preview->viewData('token')])->assertRedirect();

        $inv = Invoice::where('invoice_number', 'OLD-1')->firstOrFail();
        $this->assertSame('sent', $inv->status);
        $this->assertTrue($inv->is_imported);
        $this->assertEqualsWithDelta(3300 * 1.15, (float) $inv->total, 0.01);
        $this->assertTrue(JournalEntry::where('source_type', 'invoice')->where('source_id', $inv->id)->exists());
        $this->assertEqualsWithDelta(455 * 1.15, (float) Invoice::where('invoice_number', 'OLD-2')->first()->total, 0.01);

        $pending = app(ZatcaSyncService::class)->pendingInvoices($company);
        $this->assertCount(0, $pending, 'imported invoices must never be queued for ZATCA');
    }

    public function test_bad_rows_are_reported_and_reimporting_is_blocked(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Client::create(['company_id' => $company->id, 'name' => 'Acme Trading']);
        $body = "invoice_number,client,issue_date,due_date,description,quantity,unit_price,vat_rate\nGOOD-1,Acme Trading,2026-01-10,,Work,1,100,15\nBAD-1,Nobody Ltd,2026-01-10,,Work,1,100,15\nBAD-2,Acme Trading,not-a-date,,Work,1,100,15\nBAD-3,Acme Trading,2026-01-10,,Work,0,100,15\n";

        $preview = $this->actingAs($owner)->post(route('app.document-import.preview'), ['type' => 'invoices', 'file' => $this->csv($body)])->assertOk();
        $this->assertCount(1, $preview->viewData('docs'));
        $this->assertCount(3, $preview->viewData('problems'));

        $this->importAll($owner, 'invoices', $body);
        $again = $this->actingAs($owner)->post(route('app.document-import.preview'), ['type' => 'invoices', 'file' => $this->csv($body)]);
        $this->assertCount(0, $again->viewData('docs'), 'already imported number is not offered again');
        $this->assertSame(1, Invoice::count());
    }

    public function test_bills_import_and_post_to_payables(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Supplier::create(['company_id' => $company->id, 'name' => 'Gulf Supplies', 'is_active' => true]);

        $this->importAll($owner, 'bills', "bill_number,supplier,bill_date,due_date,description,quantity,unit_price,vat_rate,supplier_reference\nB-9,Gulf Supplies,2026-01-05,2026-02-04,Chairs,4,320,15,INV-77\n");

        $bill = Bill::where('bill_number', 'B-9')->firstOrFail();
        $this->assertSame('posted', $bill->status);
        $this->assertSame('INV-77', $bill->supplier_reference);
        $this->assertEqualsWithDelta(1280 * 1.15, (float) $bill->total, 0.01);
        $this->assertTrue(JournalEntry::where('source_type', 'bill')->where('source_id', $bill->id)->exists());
    }

    public function test_payments_settle_invoices_and_cannot_overpay(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Client::create(['company_id' => $company->id, 'name' => 'Acme Trading']);
        BankAccount::create(['company_id' => $company->id, 'name' => 'Main Bank', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true]);
        $this->importAll($owner, 'invoices', "invoice_number,client,issue_date,due_date,description,quantity,unit_price,vat_rate\nP-1,Acme Trading,2026-01-10,,Work,1,1000,15\n");

        $preview = $this->actingAs($owner)->post(route('app.document-import.preview'), ['type' => 'payments', 'file' => $this->csv("invoice_number,paid_at,amount,method,reference,bank_account\nP-1,2026-02-01,400,bank_transfer,T1,Main Bank\nP-1,2026-02-02,2000,cash,,\nNOPE,2026-02-02,10,cash,,\nP-1,2026-02-03,100,cash,,Missing Bank\n")])->assertOk();
        $this->assertCount(1, $preview->viewData('docs'));
        $this->assertCount(3, $preview->viewData('problems'));
        $this->actingAs($owner)->post(route('app.document-import.commit'), ['token' => $preview->viewData('token')]);

        $invoice = Invoice::where('invoice_number', 'P-1')->first();
        $this->assertSame('partially_paid', $invoice->status);
        $this->assertEqualsWithDelta(400, (float) $invoice->amount_paid, 0.01);
        $this->assertEqualsWithDelta(1150 - 400, $invoice->balanceDue(), 0.01);
    }

    public function test_a_preview_token_is_private_to_the_user_and_company(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Client::create(['company_id' => $company->id, 'name' => 'Acme']);
        $preview = $this->actingAs($owner)->post(route('app.document-import.preview'), ['type' => 'invoices', 'file' => $this->csv("invoice_number,client,issue_date,due_date,description,quantity,unit_price,vat_rate\nX-1,Acme,2026-01-10,,W,1,10,15\n")]);

        [, $other] = $this->setUpCompany();
        $this->actingAs($other)->post(route('app.document-import.commit'), ['token' => $preview->viewData('token')])->assertSessionHasErrors('file');
        $this->assertSame(0, Invoice::withoutGlobalScopes()->count());
    }

    public function test_pages_render_and_templates_download(): void
    {
        [, $owner] = $this->setUpCompany();
        foreach (['invoices', 'bills', 'payments'] as $type) {
            $this->actingAs($owner)->get(route('app.document-import.show', ['type' => $type]))->assertOk();
            $this->actingAs($owner)->get(route('app.document-import.template', $type))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        }
        $this->actingAs($owner)->get(route('app.document-import.show', ['type' => 'nope']))->assertNotFound();
    }
}
