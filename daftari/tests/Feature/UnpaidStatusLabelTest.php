<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Client;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Add a default 'Unpaid' status for new invoices and bills (currently
 * only 'Paid' and 'Partially Paid' exist)" — a freshly sent invoice/
 * posted bill with nothing paid against it used to read as "Sent"/just
 * the bare workflow badge, the same label a draft or a long-settled one
 * doesn't show either, with no way to tell "owes everything" apart from
 * "owes nothing left to track". Purely a display relabel for Invoice
 * (its own `status` column already tracks paid/partially_paid, just
 * never had a distinct bucket for zero-paid) and a new, separate
 * computed badge for Bill (whose `status` column never tracked payment
 * progress at all).
 */
class UnpaidStatusLabelTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        $company = Company::create(['name' => 'Dynamic Core Contracting', 'slug' => 'dcc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function makeInvoice(User $owner, float $total = 1000, float $amountPaid = 0, string $status = 'sent'): Invoice
    {
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Client A']);

        return Invoice::create([
            'company_id' => $owner->company_id, 'client_id' => $client->id, 'invoice_number' => 'INV-'.uniqid(),
            'type' => 'standard', 'issue_date' => now(), 'status' => $status, 'currency' => 'SAR',
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'amount_paid' => $amountPaid,
        ]);
    }

    private function makeBill(User $owner, float $total = 1000, float $amountPaid = 0, string $status = 'posted'): Bill
    {
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Supplier A']);

        return Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'bill_number' => 'BILL-'.uniqid(),
            'bill_date' => now(), 'status' => $status, 'currency' => 'SAR',
            'subtotal' => $total, 'vat_total' => 0, 'total' => $total, 'amount_paid' => $amountPaid,
        ]);
    }

    public function test_a_sent_invoice_with_nothing_paid_shows_unpaid_instead_of_sent(): void
    {
        $owner = $this->makeOwner();
        $invoice = $this->makeInvoice($owner, 1000, 0, 'sent');

        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))
            ->assertOk()->assertSee(__('Unpaid'))->assertDontSee(__('Sent'));
    }

    public function test_a_partially_paid_invoice_still_shows_partially_paid(): void
    {
        $owner = $this->makeOwner();
        $invoice = $this->makeInvoice($owner, 1000, 400, 'partially_paid');

        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))
            ->assertOk()->assertSee(__('Partially paid'))->assertDontSee(__('Unpaid'));
    }

    public function test_a_fully_paid_invoice_still_shows_paid(): void
    {
        $owner = $this->makeOwner();
        $invoice = $this->makeInvoice($owner, 1000, 1000, 'paid');

        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))
            ->assertOk()->assertSee(__('Paid'))->assertDontSee(__('Unpaid'));
    }

    public function test_a_draft_invoice_is_unaffected(): void
    {
        $owner = $this->makeOwner();
        $invoice = $this->makeInvoice($owner, 1000, 0, 'draft');

        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))
            ->assertOk()->assertSee(__('Draft'))->assertDontSee(__('Unpaid'));
    }

    public function test_the_unpaid_filter_on_the_invoice_index_matches_only_sent_zero_paid_invoices(): void
    {
        $owner = $this->makeOwner();
        $unpaid = $this->makeInvoice($owner, 1000, 0, 'sent');
        $partial = $this->makeInvoice($owner, 1000, 400, 'partially_paid');
        $draft = $this->makeInvoice($owner, 1000, 0, 'draft');

        $response = $this->actingAs($owner)->get(route('app.invoices.index', ['status' => 'unpaid']));

        $response->assertOk();
        $response->assertSee($unpaid->invoice_number);
        $response->assertDontSee($partial->invoice_number);
        $response->assertDontSee($draft->invoice_number);
    }

    public function test_a_posted_bill_with_nothing_paid_shows_an_unpaid_badge(): void
    {
        $owner = $this->makeOwner();
        $bill = $this->makeBill($owner, 1000, 0, 'posted');

        $this->actingAs($owner)->get(route('app.bills.show', $bill))
            ->assertOk()->assertSee(__('Unpaid'));
    }

    public function test_a_partially_paid_bill_shows_a_partially_paid_badge(): void
    {
        $owner = $this->makeOwner();
        $bill = $this->makeBill($owner, 1000, 400, 'posted');

        $this->actingAs($owner)->get(route('app.bills.show', $bill))
            ->assertOk()->assertSee(__('Partially paid'));
    }

    public function test_a_fully_paid_bill_shows_a_paid_badge(): void
    {
        $owner = $this->makeOwner();
        $bill = $this->makeBill($owner, 1000, 1000, 'posted');

        $this->actingAs($owner)->get(route('app.bills.show', $bill))
            ->assertOk()->assertSee(__('Paid'));
    }

    public function test_a_draft_bill_has_no_payment_status_badge(): void
    {
        $owner = $this->makeOwner();
        $bill = $this->makeBill($owner, 1000, 0, 'draft');

        $this->assertNull($bill->paymentStatus());
    }
}
