<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoiceTemplate;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientDocumentLanguageTest extends TestCase
{
    use RefreshDatabase;

    private function world(?string $clientLanguage, string $templateMode = 'bilingual'): array
    {
        $company = Company::create(['name' => 'Lang Co', 'name_ar' => 'شركة اللغة', 'slug' => 'lang-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);
        InvoiceTemplate::create(['company_id' => $company->id, 'name' => 'T', 'document_type' => 'all', 'layout' => 'classic', 'language_mode' => $templateMode, 'table_direction' => 'ltr', 'is_default' => true]);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Acme Trading', 'name_ar' => 'أكمي للتجارة', 'document_language' => $clientLanguage]);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Steel Beam', 'name_ar' => 'عارضة فولاذية', 'unit_price' => 100]);

        return [$company, $client, $item];
    }

    private function invoiceHtml(Company $c, Client $client, Item $item): string
    {
        $inv = Invoice::create(['company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(), 'type' => 'standard', 'status' => 'sent', 'issue_date' => now()->toDateString(), 'currency' => 'SAR', 'subtotal' => 100, 'discount_total' => 0, 'vat_total' => 15, 'total' => 115]);
        InvoiceItem::create(['invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => 'Steel Beam', 'name_ar' => 'عارضة فولاذية', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => 15, 'line_total' => 115]);

        return view('documents.print.pdf', $inv->pdfData() + ['embed' => fn () => null])->render();
    }

    private function quotationHtml(Company $c, Client $client, Item $item): string
    {
        $q = Quotation::create(['company_id' => $c->id, 'client_id' => $client->id, 'quotation_number' => 'Q-'.uniqid(), 'type' => 'standard', 'status' => 'draft', 'issue_date' => now()->toDateString(), 'currency' => 'SAR', 'subtotal' => 100, 'discount_total' => 0, 'vat_total' => 15, 'total' => 115]);
        QuotationItem::create(['quotation_id' => $q->id, 'item_id' => $item->id, 'description' => 'Steel Beam', 'name_ar' => 'عارضة فولاذية', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => 15, 'line_total' => 115]);

        return view('documents.print.pdf', $q->fresh()->pdfData() + ['embed' => fn () => null])->render();
    }

    public function test_a_client_set_to_arabic_only_prints_arabic_only_even_on_a_bilingual_template(): void
    {
        [$c, $client, $item] = $this->world('arabic_only');
        $html = $this->invoiceHtml($c, $client, $item);

        $this->assertStringContainsString('عارضة فولاذية', $html);
        $this->assertStringNotContainsString('Subtotal', $html);
    }

    public function test_a_client_with_no_language_follows_the_template(): void
    {
        [$c, $client, $item] = $this->world(null);
        $html = $this->invoiceHtml($c, $client, $item);

        $this->assertStringContainsString('Subtotal', $html);
        $this->assertStringContainsString('عارضة فولاذية', $html);
    }

    public function test_english_only_applies_to_quotations_but_a_tax_invoice_stays_bilingual(): void
    {
        [$c, $client, $item] = $this->world('english_only');

        $quote = $this->quotationHtml($c, $client, $item);
        $this->assertStringContainsString('Subtotal', $quote);
        $this->assertStringNotContainsString('عارضة فولاذية', $quote);

        $invoice = $this->invoiceHtml($c, $client, $item);
        $this->assertStringContainsString('عارضة فولاذية', $invoice, 'a tax invoice must keep its Arabic');
        $this->assertStringContainsString('Subtotal', $invoice);
    }

    public function test_the_language_is_saved_from_the_client_form_and_rejects_unknown_values(): void
    {
        [$c, $client] = $this->world(null);

        $this->put(route('app.clients.update', $client), ['type' => 'company', 'name' => 'Acme Trading', 'client_code' => 'C1', 'document_language' => 'arabic_only'])->assertRedirect();
        $this->assertSame('arabic_only', $client->fresh()->document_language);

        $this->put(route('app.clients.update', $client), ['type' => 'company', 'name' => 'Acme Trading', 'client_code' => 'C1', 'document_language' => 'klingon'])->assertSessionHasErrors('document_language');
    }

    public function test_an_issued_invoice_keeps_the_language_captured_at_issue_time(): void
    {
        [$c, $client, $item] = $this->world('arabic_only');
        $inv = Invoice::create(['company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'INV-S', 'type' => 'standard', 'status' => 'sent', 'issue_date' => now()->toDateString(), 'currency' => 'SAR', 'subtotal' => 100, 'discount_total' => 0, 'vat_total' => 15, 'total' => 115]);
        $inv->capturePartySnapshot();
        $inv->save();

        $client->update(['document_language' => 'bilingual']);

        $this->assertSame('arabic_only', $inv->fresh()->partyForDocument()->document_language);
    }
}
