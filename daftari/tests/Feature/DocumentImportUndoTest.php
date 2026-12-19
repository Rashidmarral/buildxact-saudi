<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\ImportBatch;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class DocumentImportUndoTest extends TestCase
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

    private function importAll(User $owner, string $type, string $body): void
    {
        $file = UploadedFile::fake()->createWithContent('f.csv', $body);
        $preview = $this->actingAs($owner)->post(route('app.document-import.preview'), ['type' => $type, 'file' => $file])->assertOk();
        $this->actingAs($owner)->post(route('app.document-import.commit'), ['token' => $preview->viewData('token')])->assertRedirect();
    }

    private function netLedger(int $companyId): float
    {
        return round((float) JournalEntry::where('company_id', $companyId)->with('lines')->get()
            ->sum(fn ($e) => $e->lines->sum('debit') - $e->lines->sum('credit')), 2);
    }

    public function test_undo_cancels_imported_invoices_and_reverses_the_ledger(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Client::create(['company_id' => $company->id, 'name' => 'Acme Trading', 'client_code' => 'C-1']);
        $this->importAll($owner, 'invoices', "invoice_number,client,issue_date,due_date,description,quantity,unit_price,vat_rate\nOLD-1,Acme Trading,2026-01-10,2026-02-09,Consulting,2,1500,15\n");

        $batch = ImportBatch::firstOrFail();
        $this->assertSame(1, $batch->documents_count);
        $this->assertSame($batch->id, Invoice::first()->import_batch_id);

        $this->actingAs($owner)->post(route('app.document-import.undo', $batch))->assertRedirect();

        $this->assertSame('cancelled', Invoice::first()->status);
        $this->assertSame(0.0, $this->netLedger($company->id));
        $this->assertNotNull($batch->fresh()->undone_at);
        $this->actingAs($owner)->post(route('app.document-import.undo', $batch))->assertNotFound();
    }

    public function test_undo_leaves_a_paid_invoice_and_reports_it(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Client::create(['company_id' => $company->id, 'name' => 'Acme Trading', 'client_code' => 'C-1']);
        $this->importAll($owner, 'invoices', "invoice_number,client,issue_date,due_date,description,quantity,unit_price,vat_rate\nOLD-1,Acme Trading,2026-01-10,2026-02-09,Consulting,1,1000,15\nOLD-2,Acme Trading,2026-01-11,2026-02-10,Consulting,1,500,15\n");
        $this->importAll($owner, 'payments', "invoice_number,paid_at,amount,method,reference,bank_account\nOLD-1,2026-02-01,300,bank_transfer,T-1,\n");

        $invoices = ImportBatch::where('type', 'invoices')->firstOrFail();
        $this->actingAs($owner)->post(route('app.document-import.undo', $invoices))
            ->assertRedirect()->assertSessionHas('import_failures');

        $this->assertSame('partially_paid', Invoice::where('invoice_number', 'OLD-1')->first()->status);
        $this->assertSame('cancelled', Invoice::where('invoice_number', 'OLD-2')->first()->status);
        $this->assertNull($invoices->fresh()->undone_at, 'a batch with leftovers stays undoable');

        // Undo the payment first, then the rest of the invoices can go.
        $payments = ImportBatch::where('type', 'payments')->firstOrFail();
        $this->actingAs($owner)->post(route('app.document-import.undo', $payments))->assertRedirect();
        $this->assertSame('sent', Invoice::where('invoice_number', 'OLD-1')->first()->status);
        $this->assertSame(0.0, (float) Invoice::where('invoice_number', 'OLD-1')->first()->amount_paid);

        $this->actingAs($owner)->post(route('app.document-import.undo', $invoices))->assertRedirect();
        $this->assertSame('cancelled', Invoice::where('invoice_number', 'OLD-1')->first()->status);
        $this->assertSame(0.0, $this->netLedger($company->id));
    }

    public function test_undo_voids_imported_bills(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Supplier::create(['company_id' => $company->id, 'name' => 'Gulf Supplies', 'supplier_code' => 'S-1']);
        $this->importAll($owner, 'bills', "bill_number,supplier,bill_date,due_date,description,quantity,unit_price,vat_rate,supplier_reference\nB-1,Gulf Supplies,2026-01-05,2026-02-04,Goods,1,400,15,REF-1\n");

        $this->actingAs($owner)->post(route('app.document-import.undo', ImportBatch::firstOrFail()))->assertRedirect();

        $this->assertSame('void', Bill::first()->status);
        $this->assertSame(0.0, $this->netLedger($company->id));
    }

    public function test_another_company_cannot_undo_a_batch(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Client::create(['company_id' => $company->id, 'name' => 'Acme Trading', 'client_code' => 'C-1']);
        $this->importAll($owner, 'invoices', "invoice_number,client,issue_date,due_date,description,quantity,unit_price,vat_rate\nOLD-1,Acme Trading,2026-01-10,2026-02-09,Consulting,1,1000,15\n");
        $batch = ImportBatch::firstOrFail();

        [, $other] = $this->setUpCompany();
        $this->actingAs($other)->post(route('app.document-import.undo', $batch))->assertNotFound();
        $this->assertSame('sent', Invoice::withoutGlobalScopes()->first()->status);
    }

    public function test_import_page_lists_recent_batches(): void
    {
        [$company, $owner] = $this->setUpCompany();
        Client::create(['company_id' => $company->id, 'name' => 'Acme Trading', 'client_code' => 'C-1']);
        $this->importAll($owner, 'invoices', "invoice_number,client,issue_date,due_date,description,quantity,unit_price,vat_rate\nOLD-1,Acme Trading,2026-01-10,2026-02-09,Consulting,1,1000,15\n");

        $this->actingAs($owner)->get(route('app.document-import.show', ['type' => 'invoices']))
            ->assertOk()->assertSee('Undo import');
    }
}
