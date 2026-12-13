<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceCustomerPoTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_po_is_in_the_print_data_and_rendered_on_the_document(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);
        $inv = Invoice::create(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'I-1', 'issue_date' => now(), 'due_date' => now(), 'status' => 'sent', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 0, 'vat_total' => 0, 'total' => 0, 'discount_type' => 'fixed', 'discount_value' => 0, 'customer_po' => 'PO-77123']);

        $this->assertSame('PO-77123', $inv->pdfData()['doc']['customer_po']);
        $this->actingAs($owner)->get(route('app.invoices.show', $inv))->assertOk()->assertSee('PO-77123');
    }
}
