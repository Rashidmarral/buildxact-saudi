<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EarlyPaymentDiscountTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(bool $enabled = true): array
    {
        $company = Company::create(['name' => 'E Co.', 'slug' => 'e-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'zatca_integration_mode' => 'disabled', 'early_payment_discount_enabled' => $enabled, 'early_discount_percent' => 2, 'early_discount_days' => 10]);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C']);

        return [$company, $owner, $client];
    }

    private function invoice(Company $company, Client $client, array $extra = []): Invoice
    {
        $invoice = Invoice::create($extra + ['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'I-'.uniqid(), 'issue_date' => now()->subDays(3), 'due_date' => now()->addDays(27), 'status' => 'sent', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 1000, 'vat_total' => 150, 'total' => 1150, 'discount_type' => 'fixed', 'discount_value' => 0, 'early_discount_percent' => 2, 'early_discount_days' => 10]);
        InvoiceItem::create(['invoice_id' => $invoice->id, 'description' => 'Service', 'quantity' => 1, 'unit_price' => 1000, 'vat_rate' => 15, 'vat_amount' => 150, 'line_total' => 1000]);

        return $invoice->fresh();
    }

    public function test_terms_are_printed_and_offer_availability_follows_the_deadline(): void
    {
        [$company, , $client] = $this->setUpAll();
        $open = $this->invoice($company, $client);

        $this->assertStringContainsString('2% discount if paid within 10 days', $open->earlyDiscountTerms());
        $this->assertStringContainsString('2% discount', $open->notesForPrint());
        $this->assertTrue($open->earlyDiscountAvailable());

        $late = $this->invoice($company, $client, ['issue_date' => now()->subDays(30)]);
        $this->assertFalse($late->earlyDiscountAvailable());

        $paid = $this->invoice($company, $client, ['amount_paid' => 100]);
        $this->assertFalse($paid->earlyDiscountAvailable());
    }

    public function test_nothing_happens_when_the_setting_is_off(): void
    {
        [$company, $owner, $client] = $this->setUpAll(false);
        $invoice = $this->invoice($company, $client);

        $this->assertNull($invoice->earlyDiscountTerms());
        $this->assertSame($invoice->notes, $invoice->notesForPrint());
        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))->assertOk()->assertDontSee('Early-payment offer');
        $this->get(route('app.invoices.create'))->assertOk()->assertDontSee('Early-payment discount');
    }

    public function test_invoice_page_offers_a_prefilled_credit_note(): void
    {
        [$company, $owner, $client] = $this->setUpAll();
        $invoice = $this->invoice($company, $client);

        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))->assertOk()->assertSee('Early-payment offer open until')->assertSee('Create credit note for the discount');
        $this->get(route('app.credit-notes.create', ['invoice_id' => $invoice->id, 'early_discount' => 1]))
            ->assertOk()->assertSee('Early-payment discount 2%', false)->assertSee('value="20"', false)->assertSee('Early-payment discount taken by the customer', false);
        // without the flag the normal returns-style form is shown
        $this->get(route('app.credit-notes.create', ['invoice_id' => $invoice->id]))->assertOk()->assertDontSee('Early-payment discount 2%', false)->assertSee('name="items[0][unit_price]" value="1000', false);
    }

    public function test_the_credit_note_for_the_discount_can_be_issued_and_closes_the_offer(): void
    {
        [$company, $owner, $client] = $this->setUpAll();
        $invoice = $this->invoice($company, $client);
        $line = $invoice->items->first();

        $this->actingAs($owner)->post(route('app.credit-notes.store'), [
            'invoice_id' => $invoice->id, 'issue_date' => now()->toDateString(), 'reason_type' => 'discount', 'reason' => 'Early-payment discount',
            'items' => [['invoice_item_id' => $line->id, 'description' => 'Early-payment discount 2%', 'quantity' => 1, 'unit_price' => 20, 'vat_rate' => 15]],
        ])->assertSessionHasNoErrors();

        $note = CreditNote::firstOrFail();
        $this->assertEqualsWithDelta(23.0, (float) $note->total, 0.01);
        $this->assertFalse($invoice->fresh()->earlyDiscountAvailable());
    }

    public function test_setting_and_form_fields_are_saved_only_when_enabled(): void
    {
        [$company, $owner] = $this->setUpAll(false);
        $base = ['name' => $company->name, 'invoice_prefix' => 'INV', 'primary_customer_type' => 'b2b', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up'];
        $this->actingAs($owner)->put(route('app.settings.update'), $base + ['early_payment_discount_enabled' => 1, 'early_discount_percent' => 3, 'early_discount_days' => 14])->assertSessionHasNoErrors();

        $fresh = $company->fresh();
        $this->assertTrue($fresh->early_payment_discount_enabled);
        $this->assertEquals(3, $fresh->early_discount_percent);
        $this->get(route('app.invoices.create'))->assertOk()->assertSee('Early-payment discount');
    }
}
