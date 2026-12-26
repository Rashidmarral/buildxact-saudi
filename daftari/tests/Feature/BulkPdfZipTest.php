<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class BulkPdfZipTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Zip Co.', 'slug' => 'zip-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);

        return [$company, Client::create(['company_id' => $company->id, 'client_code' => 'C-1', 'type' => 'company', 'name' => 'Zip Client'])];
    }

    private function entries(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'zt');
        file_put_contents($path, $content);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[$zip->getNameIndex($i)] = substr($zip->getFromIndex($i), 0, 4);
        }
        $zip->close();
        @unlink($path);

        return $names;
    }

    public function test_selected_invoices_come_back_as_a_zip_of_pdfs(): void
    {
        [$company, $client] = $this->setUpCompany();
        $ids = [];
        foreach ([1, 2] as $n) {
            $this->post(route('app.invoices.store'), [
                'client_id' => $client->id, 'type' => 'standard', 'issue_date' => '2026-03-01', 'due_date' => '2026-03-31',
                'items' => [['description' => 'Work '.$n, 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15]],
            ])->assertSessionDoesntHaveErrors();
        }
        $ids = Invoice::pluck('id')->all();

        $res = $this->post(route('app.invoices.bulk-pdf'), ['ids' => $ids]);

        $res->assertOk();
        $this->assertSame('application/zip', $res->headers->get('Content-Type'));
        $entries = $this->entries($res->getContent());
        $this->assertCount(2, $entries);
        foreach ($entries as $name => $head) {
            $this->assertStringEndsWith('.pdf', $name);
            $this->assertSame('%PDF', $head);
        }
    }

    public function test_quotations_and_bills_work_too_and_other_companies_are_left_out(): void
    {
        [$company, $client] = $this->setUpCompany();
        $q = Quotation::create(['company_id' => $company->id, 'client_id' => $client->id, 'quotation_number' => 'Q-1', 'status' => 'draft', 'issue_date' => '2026-03-01', 'expiry_date' => '2026-04-01', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115]);
        $supplier = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S-1', 'type' => 'company', 'name' => 'Sup']);
        $b = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'status' => 'posted', 'bill_date' => '2026-03-01', 'due_date' => '2026-03-31', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'currency' => 'SAR']);

        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = Quotation::withoutGlobalScopes()->create(['company_id' => $other->id, 'client_id' => $client->id, 'quotation_number' => 'Q-9', 'status' => 'draft', 'issue_date' => '2026-03-01', 'expiry_date' => '2026-04-01', 'subtotal' => 1, 'vat_total' => 0, 'total' => 1]);

        $this->assertSame(['Q-1.pdf'], array_keys($this->entries($this->post(route('app.quotations.bulk-pdf'), ['ids' => [$q->id, $foreign->id]])->getContent())));
        $this->assertSame(['B-1.pdf'], array_keys($this->entries($this->post(route('app.bills.bulk-pdf'), ['ids' => [$b->id]])->getContent())));
    }

    public function test_more_than_fifty_is_refused_and_the_buttons_are_on_the_lists(): void
    {
        [$company, $client] = $this->setUpCompany();

        $this->post(route('app.invoices.bulk-pdf'), ['ids' => range(1, 51)])->assertSessionHasErrors('bulk');

        $this->post(route('app.invoices.store'), [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => '2026-03-01', 'due_date' => '2026-03-31',
            'items' => [['description' => 'W', 'quantity' => 1, 'unit_price' => 10, 'vat_rate' => 15]],
        ]);
        $this->get(route('app.invoices.index'))->assertSee('Download PDFs (ZIP)');
    }
}
