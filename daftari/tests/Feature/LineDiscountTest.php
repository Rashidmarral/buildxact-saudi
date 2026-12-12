<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Quotation;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LineDiscountTest extends TestCase
{
    use RefreshDatabase;

    private const LAYOUTS = [
        'minimal', 'bordered', 'boxed', 'bilingual_classic', 'custom_letterhead', 'quotation_offer',
        'sage_classic', 'retail_classic', 'distribution_classic', 'bilingual_side_by_side', 'bilingual_stacked',
    ];

    private function setUpAll(bool $enabled = true): array
    {
        $company = Company::create(['name' => 'LD Co.', 'slug' => 'ld-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'line_discounts_enabled' => $enabled]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $plan = Plan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'price_monthly' => 100, 'price_yearly' => 1000, 'is_active' => true, 'has_quotations' => true]);
        Subscription::create(['company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Buyer Co.', 'client_code' => 'C1']);

        return [$company, $owner, $client];
    }

    private function invoicePayload(Client $client, array $line): array
    {
        return [
            'client_id' => $client->id, 'type' => 'standard', 'issue_date' => now()->toDateString(),
            'items' => [$line + ['description' => 'Pump', 'quantity' => 2, 'vat_rate' => 15]],
        ];
    }

    private function quotePayload(Client $client, array $line): array
    {
        return [
            'client_id' => $client->id, 'type' => 'quotation', 'issue_date' => now()->toDateString(),
            'expiry_date' => now()->addDays(30)->toDateString(),
            'items' => [$line + ['description' => 'Pump', 'quantity' => 2, 'vat_rate' => 15]],
        ];
    }

    public function test_a_fixed_discount_per_unit_lowers_the_charged_price_and_totals(): void
    {
        [, $owner, $client] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20,
        ]))->assertSessionHasNoErrors();

        $invoice = Invoice::firstOrFail();
        $line = $invoice->items()->firstOrFail();
        $this->assertEquals(450.0, (float) $line->unit_price);
        $this->assertEquals(470.0, (float) $line->list_price);
        $this->assertSame('fixed', $line->discount_type);
        $this->assertEquals(20.0, (float) $line->discount_value);
        $this->assertEquals(900.0, (float) $invoice->subtotal);   // 2 x 450
        $this->assertEquals(135.0, (float) $invoice->vat_total);  // 15% of 900
        $this->assertEquals(1035.0, (float) $invoice->total);
        $this->assertEquals(40.0, $line->lineDiscountTotal());
    }

    public function test_a_percent_discount_is_applied_to_the_price(): void
    {
        [, $owner, $client] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 200, 'discount_type' => 'percent', 'discount_value' => 10,
        ]))->assertSessionHasNoErrors();

        $line = Invoice::firstOrFail()->items()->firstOrFail();
        $this->assertEquals(180.0, (float) $line->unit_price);
        $this->assertEquals(200.0, (float) $line->list_price);
        $this->assertEquals(10.0, $line->discountPercent());
    }

    public function test_no_discount_stores_nothing_extra(): void
    {
        [, $owner, $client] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, ['unit_price' => 470]))
            ->assertSessionHasNoErrors();

        $line = Invoice::firstOrFail()->items()->firstOrFail();
        $this->assertEquals(470.0, (float) $line->unit_price);
        $this->assertNull($line->list_price);
        $this->assertFalse($line->hasLineDiscount());
    }

    public function test_a_discount_larger_than_the_price_is_refused(): void
    {
        [, $owner, $client] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 100, 'discount_type' => 'fixed', 'discount_value' => 150,
        ]))->assertSessionHasErrors('items.0.discount_value');

        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 100, 'discount_type' => 'percent', 'discount_value' => 120,
        ]))->assertSessionHasErrors('items.0.discount_value');

        $this->assertSame(0, Invoice::count());
    }

    public function test_the_edit_form_shows_the_original_price_and_editing_can_remove_the_discount(): void
    {
        [, $owner, $client] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20,
        ]));
        $invoice = Invoice::firstOrFail();

        $html = $this->actingAs($owner)->get(route('app.invoices.edit', $invoice))->assertOk()->getContent();
        // The form is seeded with the price BEFORE discount (470), not the
        // net 450, plus the stored discount, so editing round-trips.
        preg_match('/const EXISTING = (.*?);\n/s', $html, $m);
        $this->assertNotEmpty($m, 'EXISTING seed not found in the edit form');
        $seed = html_entity_decode(stripcslashes($m[1]));
        $this->assertStringContainsString('470', $seed);
        $this->assertStringContainsString('discount_value', $seed);
        $this->assertStringNotContainsString('450', $seed);

        $this->actingAs($owner)->put(route('app.invoices.update', $invoice), $this->invoicePayload($client, ['unit_price' => 470]))
            ->assertSessionHasNoErrors();
        $line = $invoice->fresh()->items()->firstOrFail();
        $this->assertEquals(470.0, (float) $line->unit_price);
        $this->assertNull($line->list_price);
    }

    public function test_the_pdf_and_screen_show_the_discount_on_every_layout_only_when_a_line_has_one(): void
    {
        [$company, $owner, $client] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20,
        ]));
        $discounted = Invoice::firstOrFail();

        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, ['unit_price' => 470]));
        $plain = Invoice::where('id', '!=', $discounted->id)->firstOrFail();

        foreach (self::LAYOUTS as $layout) {
            $company->invoiceTemplates()->updateOrCreate(
                ['document_type' => 'invoice'], ['name' => 'T', 'layout' => $layout, 'is_default' => true]
            );

            foreach (['documents.print.pdf', 'documents.print.body'] as $view) {
                $with = view($view, $discounted->fresh()->pdfData() + ['embed' => fn () => null])->render();
                $this->assertStringContainsString('line-discount', $with, "Discount missing in {$view} on layout {$layout}");
                $this->assertStringContainsString('470.00', $with);
                $this->assertStringContainsString('450.00', $with);

                $without = view($view, $plain->fresh()->pdfData() + ['embed' => fn () => null])->render();
                $this->assertStringNotContainsString('line-discount', $without, "Discount shown on a plain invoice in {$view} / {$layout}");
            }
        }
    }

    public function test_a_quotation_supports_line_discounts_and_converts_to_an_invoice_keeping_them(): void
    {
        [$company, $owner, $client] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.quotations.store'), $this->quotePayload($client, [
            'unit_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20,
        ]))->assertSessionHasNoErrors();
        $quotation = Quotation::firstOrFail();
        $qLine = $quotation->items()->firstOrFail();
        $this->assertEquals(450.0, (float) $qLine->unit_price);
        $this->assertEquals(470.0, (float) $qLine->list_price);

        foreach (['minimal', 'quotation_offer', 'bilingual_classic'] as $layout) {
            $company->invoiceTemplates()->updateOrCreate(
                ['document_type' => 'quotation'], ['name' => 'Q', 'layout' => $layout, 'is_default' => true]
            );
            $html = view('documents.print.pdf', $quotation->fresh()->pdfData() + ['embed' => fn () => null])->render();
            $this->assertStringContainsString('line-discount', $html, "Quotation discount missing on {$layout}");
        }

        $quotation->update(['status' => 'accepted']);
        $this->actingAs($owner)->post(route('app.quotations.convert', $quotation))->assertSessionHasNoErrors();

        $invoiceLine = Invoice::firstOrFail()->items()->firstOrFail();
        $this->assertEquals(450.0, (float) $invoiceLine->unit_price);
        $this->assertEquals(470.0, (float) $invoiceLine->list_price);
        $this->assertSame('fixed', $invoiceLine->discount_type);
    }

    public function test_duplicating_an_invoice_keeps_the_line_discount(): void
    {
        [, $owner, $client] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 470, 'discount_type' => 'percent', 'discount_value' => 10,
        ]));
        $original = Invoice::firstOrFail();

        $this->actingAs($owner)->post(route('app.invoices.duplicate', $original))->assertSessionHasNoErrors();

        $copy = Invoice::where('id', '!=', $original->id)->firstOrFail()->items()->firstOrFail();
        $this->assertEquals(423.0, (float) $copy->unit_price);
        $this->assertEquals(470.0, (float) $copy->list_price);
        $this->assertSame('percent', $copy->discount_type);
    }

    public function test_discounts_are_ignored_and_the_column_hidden_until_the_company_turns_the_setting_on(): void
    {
        [, $owner, $client] = $this->setUpAll(false);

        $form = $this->actingAs($owner)->get(route('app.invoices.create'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Discount / unit', $form);

        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20,
        ]))->assertSessionHasNoErrors();

        $line = Invoice::firstOrFail()->items()->firstOrFail();
        $this->assertEquals(470.0, (float) $line->unit_price, 'Discount must be ignored while the setting is off');
        $this->assertNull($line->list_price);
        $this->assertNull($line->discount_type);
    }

    public function test_turning_the_setting_on_from_settings_shows_the_column_and_applies_discounts(): void
    {
        [$company, $owner, $client] = $this->setUpAll(false);
        $company->update(['line_discounts_enabled' => true]);
        $owner = $owner->fresh();

        $form = $this->actingAs($owner)->get(route('app.invoices.create'))->assertOk()->getContent();
        $this->assertStringContainsString('Discount / unit', $form);

        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20,
        ]))->assertSessionHasNoErrors();
        $this->assertEquals(450.0, (float) Invoice::firstOrFail()->items()->firstOrFail()->unit_price);
    }

    public function test_an_invoice_that_already_has_discounts_keeps_them_when_the_setting_is_later_switched_off(): void
    {
        [$company, $owner, $client] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20,
        ]));
        $invoice = Invoice::firstOrFail();

        $company->update(['line_discounts_enabled' => false]);
        $owner = $owner->fresh();

        $this->actingAs($owner)->get(route('app.invoices.edit', $invoice))->assertOk()->assertSee('Discount / unit');
        $this->actingAs($owner)->put(route('app.invoices.update', $invoice), $this->invoicePayload($client, [
            'unit_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 30,
        ]))->assertSessionHasNoErrors();
        $this->assertEquals(440.0, (float) $invoice->fresh()->items()->firstOrFail()->unit_price);
    }

    public function test_printed_totals_show_item_discounts_and_overall_discount_before_vat_only_when_present(): void
    {
        [$company, $owner, $client] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, [
            'unit_price' => 470, 'discount_type' => 'fixed', 'discount_value' => 20,
        ]) + ['discount_type' => 'percentage', 'discount_value' => 10]);
        $invoice = Invoice::firstOrFail();
        $this->assertEquals(10.0, (float) $invoice->discount_value);

        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, ['unit_price' => 470]));
        $plain = Invoice::where('id', '!=', $invoice->id)->firstOrFail();

        foreach (self::LAYOUTS as $layout) {
            $company->invoiceTemplates()->updateOrCreate(
                ['document_type' => 'invoice'], ['name' => 'T', 'layout' => $layout, 'is_default' => true]
            );
            foreach (['documents.print.pdf', 'documents.print.body'] as $view) {
                $with = view($view, $invoice->fresh()->pdfData() + ['embed' => fn () => null])->render();
                $this->assertStringContainsString('Item discounts', $with, "Item discounts row missing in {$view} / {$layout}");
                $this->assertStringContainsString('(10%)', $with, "Overall discount percent missing in {$view} / {$layout}");

                $without = view($view, $plain->fresh()->pdfData() + ['embed' => fn () => null])->render();
                $this->assertStringNotContainsString('Item discounts', $without, "Item discounts row shown on a plain invoice in {$view} / {$layout}");
            }
        }
    }

    public function test_the_forms_use_the_modern_layout_and_the_edit_title_names_the_document(): void
    {
        [, $owner, $client] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.invoices.store'), $this->invoicePayload($client, ['unit_price' => 100]));
        $invoice = Invoice::firstOrFail();

        $create = $this->actingAs($owner)->get(route('app.invoices.create'))->assertOk();
        $create->assertSee('id="add-row"', false)->assertSee('id="items-empty"', false)->assertSee('id="summary-taxable"', false);

        $edit = $this->actingAs($owner)->get(route('app.invoices.edit', $invoice))->assertOk();
        $edit->assertSee('Edit invoice');
    }
}
