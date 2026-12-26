<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Zatca\ZatcaXmlGenerator;
use App\Support\Zatca\PaymentMeansCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZatcaPaymentMeansCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_method_mapping_uses_zatca_subset(): void
    {
        $this->assertSame('10', PaymentMeansCode::forMethod('cash'));
        $this->assertSame('42', PaymentMeansCode::forMethod('bank_transfer'));
        $this->assertSame('48', PaymentMeansCode::forMethod('card'));
        $this->assertSame('1', PaymentMeansCode::forMethod('other'));
        $this->assertSame('1', PaymentMeansCode::forMethod(null));
        $this->assertSame('1', PaymentMeansCode::forMethod('gift_card'));
    }

    public function test_generated_xml_carries_the_recorded_payment_method(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'vat_number' => '310464560600003']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C', 'code' => 'C1']);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1', 'type' => 'standard',
            'status' => 'issued', 'issue_date' => '2026-12-19', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'currency' => 'SAR',
        ]);
        $gen = fn () => app(ZatcaXmlGenerator::class)->generate($invoice->fresh(), '0100000', null, '43f676f6-6f8b-4e0a-afa1-2c787335db82', 7);

        $this->assertStringContainsString('<cbc:PaymentMeansCode>1</cbc:PaymentMeansCode>', $gen());

        InvoicePayment::create(['invoice_id' => $invoice->id, 'amount' => 115, 'paid_at' => '2026-12-19', 'method' => 'bank_transfer']);
        $this->assertStringContainsString('<cbc:PaymentMeansCode>42</cbc:PaymentMeansCode>', $gen());
    }

    public function test_credit_and_debit_notes_follow_the_linked_invoice_payment(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'vat_number' => '310464560600003']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C', 'code' => 'C1']);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1', 'type' => 'standard',
            'status' => 'issued', 'issue_date' => '2026-12-19', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'currency' => 'SAR',
        ]);
        InvoicePayment::create(['invoice_id' => $invoice->id, 'amount' => 115, 'paid_at' => '2026-12-19', 'method' => 'card']);

        $credit = \App\Models\CreditNote::create([
            'company_id' => $company->id, 'invoice_id' => $invoice->id, 'client_id' => $client->id, 'credit_note_number' => 'CN-1',
            'status' => 'issued', 'issue_date' => '2026-12-19', 'subtotal' => 10, 'vat_total' => 1.5, 'total' => 11.5, 'currency' => 'SAR', 'reason' => 'Return',
        ]);
        $xml = app(ZatcaXmlGenerator::class)->generateForCreditNote($credit->fresh(), '0100000', null, '43f676f6-6f8b-4e0a-afa1-2c787335db82', 8);
        $this->assertStringContainsString('<cbc:PaymentMeansCode>48</cbc:PaymentMeansCode>', $xml);
    }
}
