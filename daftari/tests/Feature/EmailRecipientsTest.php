<?php

namespace Tests\Feature;

use App\Mail\InvoiceMail;
use App\Mail\QuotationMail;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EmailRecipientsTest extends TestCase
{
    use RefreshDatabase;

    private function setUpDoc(): array
    {
        $c = Company::create(['name' => 'E', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $c->id, 'name' => 'Acme', 'email' => 'main@acme.sa']);
        ClientContact::create(['client_id' => $client->id, 'name' => 'AP', 'email' => 'ap@acme.sa']);
        $inv = Invoice::create(['company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1', 'type' => 'simplified', 'status' => 'sent', 'issue_date' => now(), 'due_date' => now()->addDays(10), 'subtotal' => 100, 'vat_amount' => 15, 'total' => 115]);
        $q = Quotation::create(['company_id' => $c->id, 'client_id' => $client->id, 'quotation_number' => 'Q-1', 'status' => 'sent', 'issue_date' => now(), 'expiry_date' => now()->addDays(10), 'subtotal' => 100, 'vat_amount' => 15, 'total' => 115]);
        $this->actingAs($u);

        return [$inv, $q];
    }

    public function test_default_send_still_goes_to_the_main_address_only(): void
    {
        Mail::fake();
        [$inv] = $this->setUpDoc();

        $this->post(route('app.invoices.email', $inv))->assertSessionDoesntHaveErrors();

        Mail::assertQueued(InvoiceMail::class, fn ($m) => $m->hasTo('main@acme.sa') && ! $m->hasCc('x@y.sa') && $m->personalNote === null);
    }

    public function test_it_can_go_to_a_saved_contact_with_cc_and_a_note(): void
    {
        Mail::fake();
        [$inv, $q] = $this->setUpDoc();
        $body = ['recipients' => ['ap@acme.sa'], 'cc' => 'boss@acme.sa; cfo@acme.sa', 'note' => 'Please pay by Thursday.'];

        $this->post(route('app.invoices.email', $inv), $body)->assertSessionDoesntHaveErrors();
        $this->post(route('app.quotations.email', $q), $body)->assertSessionDoesntHaveErrors();

        Mail::assertQueued(InvoiceMail::class, fn ($m) => $m->hasTo('ap@acme.sa') && ! $m->hasTo('main@acme.sa') && $m->hasCc('boss@acme.sa') && $m->hasCc('cfo@acme.sa') && str_contains($m->render(), 'Please pay by Thursday.'));
        Mail::assertQueued(QuotationMail::class, fn ($m) => $m->hasTo('ap@acme.sa') && $m->personalNote === 'Please pay by Thursday.');
    }

    public function test_only_the_clients_own_addresses_and_valid_cc_are_accepted(): void
    {
        Mail::fake();
        [$inv] = $this->setUpDoc();

        $this->post(route('app.invoices.email', $inv), ['recipients' => ['stranger@evil.com']])->assertSessionHasErrors('recipients');
        $this->post(route('app.invoices.email', $inv), ['cc' => 'not-an-email'])->assertSessionHasErrors('cc');
        $this->post(route('app.invoices.email', $inv), ['cc' => 'a@a.sa b@a.sa c@a.sa d@a.sa e@a.sa f@a.sa'])->assertSessionHasErrors('cc');
        Mail::assertNothingQueued();
    }

    public function test_the_pages_offer_the_email_to_options(): void
    {
        [$inv, $q] = $this->setUpDoc();
        $this->get(route('app.invoices.show', $inv))->assertOk()->assertSee('ap@acme.sa');
        $this->get(route('app.quotations.show', $q))->assertOk()->assertSee('Personal note');
    }
}
