<?php

namespace Tests\Feature;

use App\Mail\InvoiceMail;
use App\Mail\OverdueInvoiceReminderMail;
use App\Mail\QuotationMail;
use App\Mail\StatementMail;
use App\Models\Client;
use App\Models\Company;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailTemplateTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Acme Trading', 'slug' => 'acme-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $this->owner = User::factory()->create(['role' => 'owner', 'company_id' => $this->company->id, 'status' => 'active']);
        $this->client = Client::create(['company_id' => $this->company->id, 'name' => 'Zaid <b>Ltd</b>']);
    }

    private function invoice(): Invoice
    {
        $invoice = Invoice::create([
            'company_id' => $this->company->id, 'client_id' => $this->client->id, 'invoice_number' => 'INV-77', 'type' => 'standard',
            'issue_date' => now()->subDays(40)->toDateString(), 'due_date' => now()->subDays(10)->toDateString(), 'currency' => 'SAR',
            'discount_type' => 'fixed', 'discount_value' => 0,
        ]);
        $line = new InvoiceItem(['invoice_id' => $invoice->id, 'description' => 'x', 'quantity' => 1, 'unit_price' => 100, 'vat_rate' => 15, 'sort_order' => 0]);
        $line->recalculate();
        $line->save();
        $invoice->refresh()->recalculateTotals();

        return $invoice->load('company', 'client');
    }

    private function template(string $key, string $subject, string $body): void
    {
        EmailTemplate::create(['company_id' => $this->company->id, 'key' => $key, 'subject' => $subject, 'body' => $body]);
    }

    public function test_without_a_template_the_built_in_wording_is_used(): void
    {
        $mail = new InvoiceMail($this->invoice(), 'pdf');

        $this->assertSame('Invoice INV-77 from Acme Trading', $mail->envelope()->subject);
        $html = $mail->render();
        $this->assertStringContainsString('Please find attached invoice INV-77 from Acme Trading', $html);
    }

    public function test_an_invoice_template_replaces_subject_and_opening_but_keeps_the_details_and_button(): void
    {
        $this->template('invoice', 'Your invoice {invoice_number} ({total})', "Hello {client_name},\nThanks for choosing {company_name}.\nPay by {due_date}.");
        $invoice = $this->invoice();
        $mail = new InvoiceMail($invoice, 'pdf');

        $subject = $mail->envelope()->subject;
        $this->assertStringStartsWith('Your invoice INV-77 (', $subject);
        $this->assertStringContainsString('115.00', $subject);
        $html = $mail->render();
        $this->assertStringContainsString('Thanks for choosing Acme Trading', $html);
        $this->assertStringContainsString('Pay by '.$invoice->due_date->format('Y-m-d'), $html);
        $this->assertStringNotContainsString('Please find attached invoice', $html);
        // The fixed parts remain.
        $this->assertStringContainsString('View &amp; pay online', $html);
        $this->assertStringContainsString('Balance due', $html);
    }

    public function test_client_names_and_template_text_cannot_inject_markup(): void
    {
        $this->template('invoice', 'S', "Dear {client_name} <script>alert(1)</script>");
        $html = (new InvoiceMail($this->invoice(), 'pdf'))->render();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<b>Ltd</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Ltd&lt;/b&gt;', $html);
    }

    public function test_each_reminder_tier_uses_its_own_template(): void
    {
        $invoice = $this->invoice();
        $this->template('reminder_2', 'Second: {invoice_number}', 'Overdue by {days_overdue} days, {client_name}.');

        $this->assertSame('Second: INV-77', (new OverdueInvoiceReminderMail($invoice, 2))->envelope()->subject);
        $this->assertStringContainsString('Overdue by 10 days', (new OverdueInvoiceReminderMail($invoice, 2))->render());
        // Tier 1 has no template and keeps its default.
        $this->assertStringContainsString('Payment reminder: invoice INV-77', (new OverdueInvoiceReminderMail($invoice, 1))->envelope()->subject);
    }

    public function test_quotation_and_statement_templates_apply(): void
    {
        $this->template('statement', 'Account summary from {company_name}', 'Balance {balance} for {client_name}.');
        $mail = new StatementMail($this->client, $this->company, 250.0, 'pdf', 'SAR');
        $this->assertSame('Account summary from Acme Trading', $mail->envelope()->subject);
        $this->assertStringContainsString('Balance', $mail->render());

        $this->template('quotation', '{document_type} {quotation_number}!', 'Valid until {expiry_date}.');
        $q = Quotation::create(['company_id' => $this->company->id, 'client_id' => $this->client->id, 'quotation_number' => 'Q-9', 'type' => 'quotation', 'issue_date' => now()->toDateString(), 'expiry_date' => now()->addDays(10)->toDateString(), 'status' => 'draft', 'subtotal' => 0, 'vat_total' => 0, 'total' => 0]);
        $qm = new QuotationMail($q->load('company', 'client'), 'pdf');
        $this->assertSame('Quotation Q-9!', $qm->envelope()->subject);
        $this->assertStringContainsString('Valid until '.now()->addDays(10)->format('Y-m-d'), $qm->render());
    }

    public function test_an_unknown_placeholder_is_left_visible(): void
    {
        $this->template('invoice', 'Hi {oops}', 'Body {oops}');
        $this->assertSame('Hi {oops}', (new InvoiceMail($this->invoice(), 'pdf'))->envelope()->subject);
    }

    public function test_the_settings_page_saves_and_resets_a_template(): void
    {
        $this->actingAs($this->owner)->get(route('app.email-templates.index'))->assertOk()->assertSee('Invoice email')->assertSee('{invoice_number}');

        $this->put(route('app.email-templates.update', 'invoice'), ['subject' => 'Custom {invoice_number}', 'body' => 'Custom body'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('email_templates', ['company_id' => $this->company->id, 'key' => 'invoice', 'subject' => 'Custom {invoice_number}']);

        $this->put(route('app.email-templates.update', 'invoice'), ['subject' => 'Edited', 'body' => 'Edited body'])->assertSessionHasNoErrors();
        $this->assertSame(1, EmailTemplate::count());

        $this->delete(route('app.email-templates.reset', 'invoice'))->assertRedirect();
        $this->assertSame(0, EmailTemplate::count());

        $this->put(route('app.email-templates.update', 'nope'), ['subject' => 'x', 'body' => 'y'])->assertNotFound();
        $this->put(route('app.email-templates.update', 'invoice'), ['subject' => '', 'body' => 'y'])->assertSessionHasErrors('subject');
    }

    public function test_another_companys_template_is_neither_listed_nor_used(): void
    {
        $other = Company::create(['name' => 'Other Co.', 'slug' => 'other-'.uniqid(), 'status' => 'active']);
        EmailTemplate::create(['company_id' => $other->id, 'key' => 'invoice', 'subject' => 'Leaked subject', 'body' => 'Leaked body']);

        $this->actingAs($this->owner)->get(route('app.email-templates.index'))->assertOk()->assertDontSee('Leaked subject');
        $invoice = $this->invoice();
        $this->assertSame('Invoice INV-77 from Acme Trading', (new InvoiceMail($invoice, 'pdf'))->envelope()->subject);
        $this->assertStringNotContainsString('Leaked body', (new InvoiceMail($invoice, 'pdf'))->render());
    }
}
