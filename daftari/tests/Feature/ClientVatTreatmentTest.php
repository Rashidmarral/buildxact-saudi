<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientVatTreatmentTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        TaxRate::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        return [$company, $owner];
    }

    private function line(Invoice $inv, array $x = []): InvoiceItem
    {
        $l = new InvoiceItem($x + ['invoice_id' => $inv->id, 'description' => 'Goods', 'quantity' => 2, 'unit_price' => 100, 'vat_rate' => 15, 'sort_order' => 0]);
        $l->recalculate();
        $l->save();

        return $l->fresh();
    }

    private function invoiceFor(Company $c, Client $cl): Invoice
    {
        return Invoice::create(['company_id' => $c->id, 'client_id' => $cl->id, 'invoice_number' => 'I-'.uniqid(), 'type' => 'standard', 'status' => 'draft', 'issue_date' => now()->toDateString(), 'currency' => 'SAR']);
    }

    public function test_an_export_client_zero_rates_every_line_with_its_zatca_reason(): void
    {
        [$company] = $this->setUpCompany();
        $client = Client::create(['company_id' => $company->id, 'name' => 'Export Co', 'vat_treatment' => 'zero_rated', 'vat_exemption_reason_code' => 'VATEX-SA-32']);

        $line = $this->line($this->invoiceFor($company, $client));

        $this->assertSame(0.0, (float) $line->vat_rate);
        $this->assertSame(0.0, (float) $line->vat_amount);
        $this->assertSame(200.0, (float) $line->line_total);
        $this->assertSame(TaxRate::TYPE_ZERO_RATED, $line->taxRate->type);
        $this->assertSame('VATEX-SA-32', $line->taxRate->exemption_reason_code);
    }

    public function test_exempt_and_outside_scope_clients_get_their_own_rates_reused_across_lines(): void
    {
        [$company] = $this->setUpCompany();
        $ex = Client::create(['company_id' => $company->id, 'name' => 'Bank', 'vat_treatment' => 'exempt', 'vat_exemption_reason_code' => 'VATEX-SA-29']);
        $oos = Client::create(['company_id' => $company->id, 'name' => 'Abroad', 'vat_treatment' => 'not_subject', 'vat_exemption_reason_code' => 'VATEX-SA-OOS', 'vat_exemption_reason_text' => 'Supply outside the Kingdom']);

        $a = $this->line($this->invoiceFor($company, $ex));
        $b = $this->line($this->invoiceFor($company, $ex));
        $c = $this->line($this->invoiceFor($company, $oos));

        $this->assertSame($a->tax_rate_id, $b->tax_rate_id, 'the same treatment reuses one tax rate');
        $this->assertSame(TaxRate::TYPE_EXEMPT, $a->taxRate->type);
        $this->assertSame(TaxRate::TYPE_NOT_SUBJECT, $c->taxRate->type);
        $this->assertSame('Supply outside the Kingdom', $c->taxRate->exemption_reason_text);
    }

    public function test_standard_clients_and_lines_with_their_own_rate_are_untouched(): void
    {
        [$company] = $this->setUpCompany();
        $std = Client::create(['company_id' => $company->id, 'name' => 'Local']);
        $fixed = Client::create(['company_id' => $company->id, 'name' => 'Export', 'vat_treatment' => 'zero_rated', 'vat_exemption_reason_code' => 'VATEX-SA-33']);
        $own = TaxRate::where('company_id', $company->id)->where('type', TaxRate::TYPE_STANDARD)->first();

        $this->assertSame(15.0, (float) $this->line($this->invoiceFor($company, $std))->vat_rate);
        $this->assertSame(30.0, (float) $this->line($this->invoiceFor($company, $std))->vat_amount);
        $kept = $this->line($this->invoiceFor($company, $fixed), ['tax_rate_id' => $own->id]);
        $this->assertSame(15.0, (float) $kept->vat_rate, 'an explicit line tax rate wins');
    }

    public function test_client_form_requires_a_matching_reason_and_clears_it_for_standard(): void
    {
        [, $owner] = $this->setUpCompany();
        $this->actingAs($owner);
        $base = ['name' => 'Buyer', 'client_code' => 'C-77', 'type' => 'company', 'is_vat_registered' => 0];

        $this->post(route('app.clients.store'), $base + ['vat_treatment' => 'zero_rated'])->assertSessionHasErrors('vat_exemption_reason_code');
        $this->post(route('app.clients.store'), $base + ['vat_treatment' => 'zero_rated', 'vat_exemption_reason_code' => 'VATEX-SA-29'])->assertSessionHasErrors('vat_exemption_reason_code');
        $this->post(route('app.clients.store'), $base + ['vat_treatment' => 'not_subject'])->assertSessionHasErrors('vat_exemption_reason_text');

        $this->post(route('app.clients.store'), $base + ['vat_treatment' => 'exempt', 'vat_exemption_reason_code' => 'VATEX-SA-30', 'vat_exemption_certificate' => 'EX-7'])->assertSessionHasNoErrors();
        $client = Client::where('name', 'Buyer')->firstOrFail();
        $this->assertSame('exempt', $client->vat_treatment);
        $this->assertSame('0.00', (string) $client->default_vat_rate, 'the form defaults to 0% for this client');

        $this->put(route('app.clients.update', $client), $base + ['vat_treatment' => 'standard', 'vat_exemption_reason_code' => 'VATEX-SA-30'])->assertSessionHasNoErrors();
        $client->refresh();
        $this->assertNull($client->vat_treatment);
        $this->assertNull($client->vat_exemption_reason_code);
    }
}
