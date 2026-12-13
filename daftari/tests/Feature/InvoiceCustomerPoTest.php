<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceCustomerPoTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_po_prints_on_every_layout_screen_and_pdf(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);
        $inv = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'I-1', 'issue_date' => now(), 'due_date' => now(), 'status' => 'sent', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 0, 'vat_total' => 0, 'total' => 0, 'discount_type' => 'fixed', 'discount_value' => 0, 'customer_po' => 'PO-77123']);
        $this->assertSame('PO-77123', $inv->pdfData()['doc']['customer_po']);

        $layouts = ['minimal', 'bordered', 'boxed', 'bilingual_classic', 'custom_letterhead', 'quotation_offer', 'sage_classic', 'retail_classic', 'distribution_classic'];
        $this->assertNotEmpty($layouts);

        foreach ($layouts as $layout) {
            $template = new InvoiceTemplate(['layout' => $layout, 'company_id' => $company->id, 'name' => $layout, 'accent_color' => '#0f766e']);
            $data = $inv->pdfData();
            $data['template'] = $template;
            $this->assertStringContainsString('PO-77123', view('documents.print.body', ['doc' => $data['doc'], 'company' => $inv->company, 'template' => $template])->render(), "screen / $layout");
            $this->assertStringContainsString('PO-77123', view('documents.print.pdf', $data + ['embed' => fn ($p) => null])->render(), "pdf / $layout");
        }
    }
}
