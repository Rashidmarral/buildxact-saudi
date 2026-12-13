<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RefundShortcutTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_credit_note_offers_a_refund_that_prefills_a_customer_refund_voucher(): void
    {
        $owner = $this->owner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Acme Trading']);
        $invoice = Invoice::create(['company_id' => $owner->company_id, 'client_id' => $client->id, 'invoice_number' => 'I-1', 'issue_date' => now(), 'due_date' => now(), 'status' => 'paid', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'discount_type' => 'fixed', 'discount_value' => 0]);
        $cn = CreditNote::create(['company_id' => $owner->company_id, 'invoice_id' => $invoice->id, 'client_id' => $client->id, 'credit_note_number' => 'CN-1', 'issue_date' => now(), 'status' => 'issued', 'subtotal' => 100, 'vat_total' => 15, 'total' => 115, 'currency' => 'SAR']);

        $show = $this->actingAs($owner)->get(route('app.credit-notes.show', $cn))->assertOk()->assertSee('Refund this');
        $this->assertStringContainsString('is_customer_refund=1', html_entity_decode($show->getContent()));

        $form = $this->actingAs($owner)->get(route('app.payment-vouchers.create', ['party_type' => 'customer', 'client_id' => $client->id, 'payee_name' => 'Acme Trading', 'amount' => '115.00', 'is_customer_refund' => 1, 'notes' => 'Refund for credit note CN-1']))->assertOk();
        $html = $form->getContent();
        $this->assertMatchesRegularExpression('/name="party_type"[^>]*value="customer"/', $html);
        $this->assertMatchesRegularExpression('/name="amount"[^>]*value="115.00"/', $html);
        $this->assertMatchesRegularExpression('/name="is_customer_refund"[^>]*checked/', $html);
        $form->assertSee('Refund for credit note CN-1');
    }

    public function test_purchase_return_offers_a_refund_received_receipt_voucher(): void
    {
        $owner = $this->owner();
        $supplier = Supplier::create(['company_id' => $owner->company_id, 'name' => 'Gulf Supplies', 'is_active' => true]);
        $bill = \App\Models\Bill::create(['company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'bill_number' => 'B-1', 'bill_date' => now(), 'due_date' => now(), 'status' => 'posted', 'currency' => 'SAR', 'subtotal' => 200, 'vat_total' => 30, 'total' => 230]);
        $pr = PurchaseReturn::create(['company_id' => $owner->company_id, 'bill_id' => $bill->id, 'supplier_id' => $supplier->id, 'return_number' => 'PR-1', 'issue_date' => now(), 'status' => 'issued', 'subtotal' => 200, 'vat_total' => 30, 'total' => 230, 'currency' => 'SAR']);

        $this->actingAs($owner)->get(route('app.purchase-returns.show', $pr))->assertOk()->assertSee('Record refund received');

        $form = $this->actingAs($owner)->get(route('app.receipt-vouchers.create', ['party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payer_name' => 'Gulf Supplies', 'amount' => '230.00', 'is_supplier_refund' => 1, 'notes' => 'Refund for purchase return PR-1']))->assertOk();
        $html = $form->getContent();
        $this->assertMatchesRegularExpression('/name="party_type"[^>]*value="supplier"/', $html);
        $this->assertMatchesRegularExpression('/name="amount"[^>]*value="230.00"/', $html);
        $this->assertMatchesRegularExpression('/name="is_supplier_refund"[^>]*checked/', $html);
    }

    public function test_the_shortcut_is_hidden_from_users_without_cash_and_bank_access(): void
    {
        $owner = $this->owner();
        $member = User::factory()->create(['role' => 'member', 'company_id' => $owner->company_id, 'status' => 'active']);
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Acme']);
        $invoice = Invoice::create(['company_id' => $owner->company_id, 'client_id' => $client->id, 'invoice_number' => 'I-2', 'issue_date' => now(), 'due_date' => now(), 'status' => 'paid', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => 10, 'vat_total' => 0, 'total' => 10, 'discount_type' => 'fixed', 'discount_value' => 0]);
        $cn = CreditNote::create(['company_id' => $owner->company_id, 'invoice_id' => $invoice->id, 'client_id' => $client->id, 'credit_note_number' => 'CN-2', 'issue_date' => now(), 'status' => 'issued', 'subtotal' => 10, 'vat_total' => 0, 'total' => 10, 'currency' => 'SAR']);

        $page = $this->actingAs($member)->get(route('app.credit-notes.show', $cn));
        if ($page->status() === 200) {
            $page->assertDontSee('Refund this');
        } else {
            $this->assertContains($page->status(), [403, 302]);
        }
    }
}
