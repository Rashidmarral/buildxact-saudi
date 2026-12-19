<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\InvoiceTemplate;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdfCompanyPhoneTest extends TestCase
{
    use RefreshDatabase;

    private function html(string $layout, ?string $phone, string $mode = 'bilingual'): string
    {
        $company = Company::create(['name' => 'Phone Co', 'name_ar' => 'شركة', 'slug' => 'ph-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'phone' => $phone]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $this->actingAs($owner);
        InvoiceTemplate::create(['company_id' => $company->id, 'name' => 'T', 'document_type' => 'all', 'layout' => $layout, 'language_mode' => $mode, 'table_direction' => 'ltr', 'is_default' => true]);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Acme']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Beam', 'unit_price' => 100]);
        $q = Quotation::create(['company_id' => $company->id, 'client_id' => $client->id, 'quotation_number' => 'Q-1', 'type' => 'standard', 'status' => 'draft', 'issue_date' => now()->toDateString(), 'currency' => 'SAR', 'subtotal' => 100, 'discount_total' => 0, 'vat_total' => 15, 'total' => 115]);
        QuotationItem::create(['quotation_id' => $q->id, 'item_id' => $item->id, 'description' => 'Beam', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => 15, 'line_total' => 115]);

        return view('documents.print.pdf', $q->fresh()->pdfData() + ['embed' => fn () => null])->render();
    }

    public function test_the_company_phone_prints_on_a_quotation_in_every_layout(): void
    {
        foreach (['minimal', 'bordered', 'boxed', 'bilingual_classic', 'custom_letterhead', 'quotation_offer', 'sage_classic', 'retail_classic', 'distribution_classic'] as $layout) {
            $this->assertStringContainsString('+966 11 555 0100', $this->html($layout, '+966 11 555 0100'), "layout $layout lost the company phone");
        }
    }

    public function test_the_contact_line_follows_the_language_mode_and_is_absent_without_a_phone(): void
    {
        $this->assertStringContainsString('للتواصل والاستفسار', $this->html('minimal', '0551234567', 'arabic_only'));
        $this->assertStringNotContainsString('For inquiries call', $this->html('minimal', '0551234567', 'arabic_only'));
        $this->assertStringContainsString('For inquiries call', $this->html('minimal', '0551234567', 'english_only'));
        $this->assertStringNotContainsString('For inquiries call', $this->html('minimal', null));
    }
}
