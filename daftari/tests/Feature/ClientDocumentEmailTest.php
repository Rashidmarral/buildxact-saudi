<?php

namespace Tests\Feature;

use App\Mail\DocumentMail;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\DebitNote;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ClientDocumentEmailTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCompany(?string $clientEmail = 'client@example.com'): array
    {
        $company = Company::create(['name' => 'Doc Co', 'slug' => 'doc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Big Client', 'email' => $clientEmail]);
        $invoice = Invoice::forceCreate(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1', 'status' => 'sent', 'issue_date' => '2027-03-01', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115]);

        return [$owner, $company, $client, $invoice];
    }

    public function test_credit_debit_delivery_notes_and_sales_orders_are_emailed_and_recorded(): void
    {
        Mail::fake();
        [$owner, $company, $client, $invoice] = $this->setUpCompany();
        $this->actingAs($owner);

        $cn = CreditNote::forceCreate(['company_id' => $company->id, 'invoice_id' => $invoice->id, 'client_id' => $client->id, 'credit_note_number' => 'CN-1', 'issue_date' => '2027-03-02', 'status' => 'issued', 'subtotal' => 10, 'vat_total' => 1.5, 'total' => 11.5, 'currency' => 'SAR']);
        $dn = DebitNote::forceCreate(['company_id' => $company->id, 'invoice_id' => $invoice->id, 'client_id' => $client->id, 'debit_note_number' => 'DN-1', 'issue_date' => '2027-03-02', 'status' => 'issued', 'subtotal' => 10, 'vat_total' => 1.5, 'total' => 11.5, 'currency' => 'SAR']);
        $dl = DeliveryNote::forceCreate(['company_id' => $company->id, 'client_id' => $client->id, 'invoice_id' => $invoice->id, 'delivery_note_number' => 'DL-1', 'status' => 'issued', 'issue_date' => '2027-03-02']);
        $so = SalesOrder::forceCreate(['company_id' => $company->id, 'client_id' => $client->id, 'order_number' => 'SO-1', 'order_date' => '2027-03-02', 'status' => 'confirmed', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115]);
        SalesOrderItem::forceCreate(['sales_order_id' => $so->id, 'description' => 'Widget', 'quantity' => 2, 'unit_price' => 50, 'vat_rate' => 15, 'vat_amount' => 15, 'line_total' => 100]);

        foreach ([
            ['app.credit-notes.email', $cn, 'Credit Note'], ['app.debit-notes.email', $dn, 'Debit Note'],
            ['app.delivery-notes.email', $dl, 'Delivery Note'], ['app.sales-orders.email', $so, 'Sales Order'],
        ] as [$route, $doc, $label]) {
            $this->post(route($route, $doc))->assertSessionHas('status');
            $doc->refresh();
            $this->assertSame('client@example.com', $doc->emailed_to, $label);
            $this->assertNotNull($doc->emailed_at, $label);
        }

        Mail::assertQueued(DocumentMail::class, 4);
        Mail::assertQueued(DocumentMail::class, fn ($m) => $m->hasTo('client@example.com') && $m->typeLabel === 'Sales Order' && count($m->attachments()) === 1);
        $this->assertStringContainsString('CN-1', (new DocumentMail($company, 'Credit Note', 'CN-1', 'Big Client', ['Total' => '11.50'], '%PDF'))->render());

        // The sales order has a PDF download now too.
        $this->get(route('app.sales-orders.pdf', $so))->assertOk();
    }

    public function test_voided_cancelled_draft_or_client_without_email_is_refused(): void
    {
        Mail::fake();
        [$owner, $company, $client, $invoice] = $this->setUpCompany(null);
        $this->actingAs($owner);

        $cn = CreditNote::forceCreate(['company_id' => $company->id, 'invoice_id' => $invoice->id, 'client_id' => $client->id, 'credit_note_number' => 'CN-2', 'issue_date' => '2027-03-02', 'status' => 'issued', 'subtotal' => 10, 'vat_total' => 1.5, 'total' => 11.5, 'currency' => 'SAR']);
        $this->post(route('app.credit-notes.email', $cn))->assertSessionHasErrors('email');   // client has no email

        $client->update(['email' => 'client@example.com']);
        $cn->update(['status' => 'void']);
        $this->post(route('app.credit-notes.email', $cn))->assertSessionHasErrors('email');   // void

        $draft = SalesOrder::forceCreate(['company_id' => $company->id, 'client_id' => $client->id, 'order_number' => 'SO-2', 'order_date' => '2027-03-02', 'status' => 'draft', 'currency' => 'SAR', 'subtotal' => 0, 'vat_total' => 0, 'total' => 0]);
        $this->post(route('app.sales-orders.email', $draft))->assertSessionHasErrors('email');

        Mail::assertNothingQueued();
        Mail::assertNothingSent();
    }
}
