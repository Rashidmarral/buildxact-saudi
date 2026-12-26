<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Services\Zatca\ZatcaXmlGenerator;
use App\Support\Zatca\UnitCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ZatcaUnitCodeAndExpiryTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalize_keeps_valid_codes_maps_common_mistakes_and_falls_back(): void
    {
        $this->assertSame('KGM', UnitCode::normalize('KGM'));
        $this->assertSame('KGM', UnitCode::normalize(' kg '));
        $this->assertSame('PCE', UnitCode::normalize('PCS'));
        $this->assertSame('HUR', UnitCode::normalize('hr'));
        $this->assertSame('E48', UnitCode::normalize('E48'));
        $this->assertSame('DZN', UnitCode::normalize('DZN'));
        $this->assertSame('PCE', UnitCode::normalize('whatever'));
        $this->assertSame('PCE', UnitCode::normalize(null));
        $this->assertSame('PCE', UnitCode::normalize(''));
    }

    public function test_the_seeded_default_units_are_all_picker_valid(): void
    {
        $company = Company::create(['name' => 'U Co', 'slug' => 'u-'.uniqid()]);
        Unit::seedDefaults($company->id);

        foreach (Unit::withoutGlobalScopes()->where('company_id', $company->id)->get() as $unit) {
            $this->assertContains($unit->code, UnitCode::allowed(), "seeded unit {$unit->name} uses {$unit->code}");
        }
    }

    public function test_the_unit_form_rejects_a_code_that_is_not_a_un_ece_code(): void
    {
        $company = Company::create(['name' => 'U Co', 'slug' => 'u-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);

        $this->actingAs($owner)->post(route('app.units.store'), ['name' => 'Bad', 'code' => 'ZZZZ'])->assertSessionHasErrors('code');
        $this->actingAs($owner)->post(route('app.units.store'), ['name' => 'Good', 'code' => 'KGM'])->assertSessionHasNoErrors();
    }

    public function test_an_invalid_free_typed_unit_code_never_reaches_the_xml(): void
    {
        $company = Company::create(['name' => 'U Co', 'slug' => 'u-'.uniqid(), 'vat_number' => '300012345600003']);
        TaxRate::seedDefaults($company->id);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Buyer']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Cable', 'unit_price' => 10, 'unit_code' => 'ROLLS??']);
        $invoice = Invoice::create([
            'company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'U-1', 'type' => 'standard',
            'issue_date' => now()->toDateString(), 'currency' => 'SAR',
        ]);
        $line = new InvoiceItem(['invoice_id' => $invoice->id, 'item_id' => $item->id, 'description' => 'Cable', 'quantity' => 2, 'unit_price' => 10, 'vat_rate' => 15, 'sort_order' => 0]);
        $line->recalculate();
        $line->save();
        $invoice->refresh();
        $invoice->recalculateTotals();

        $xml = (new ZatcaXmlGenerator())->generate($invoice->load('items.taxRate', 'company', 'client'), '0100000', null, 'u-1', 1);

        $this->assertStringContainsString('unitCode="PCE"', $xml);
        $this->assertStringNotContainsString('ROLLS', $xml);
    }

    public function test_certificate_expiry_command_is_registered_and_quiet_without_certificates(): void
    {
        $this->artisan('zatca:send-certificate-expiry-reminders')->assertSuccessful();
    }
}
