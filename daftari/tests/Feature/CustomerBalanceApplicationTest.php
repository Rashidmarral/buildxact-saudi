<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Client;
use App\Models\Company;
use App\Models\BankAccount;
use App\Models\Currency;
use App\Models\PaymentVoucher;
use App\Models\ReceiptVoucher;
use App\Services\Accounting\LedgerPostingService;
use App\Models\JournalEntryLine;
use App\Models\PurchaseReturn;
use App\Models\InventoryCostConsumption;
use App\Models\InventoryCostLayer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerBalanceApplicationTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(string $method = 'fifo'): array
    {
        $company = Company::create(['name' => 'Fifo Co.', 'slug' => 'ff-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'inventory_costing_method' => $method, 'zatca_integration_mode' => 'disabled']);
        Account::seedSystemAccounts($company->id);
        AccountMapping::seedDefaults($company->id);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Supplier']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Customer']);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Main', 'is_default' => true]);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'track_inventory' => true, 'type' => 'product', 'purchase_price' => 5, 'unit_price' => 100, 'vat_rate' => 15]);

        return [$company, $owner, $supplier, $client, $warehouse, $item];
    }

    private function advance(User $owner, $supplier, BankAccount $bank, float $amount): PaymentVoucher
    {
        $this->actingAs($owner)->post(route('app.payment-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payee_name' => $supplier->name,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'is_supplier_advance' => '1',
        ])->assertSessionHasNoErrors();

        return PaymentVoucher::where('is_supplier_advance', true)->latest('id')->firstOrFail();
    }

    private function supplierRefund(User $owner, $supplier, BankAccount $bank, float $amount, ?PaymentVoucher $advance = null)
    {
        return $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'bank_account_id' => $bank->id, 'party_type' => 'supplier', 'supplier_id' => $supplier->id, 'payer_name' => $supplier->name,
            'date' => now()->toDateString(), 'amount' => $amount, 'method' => 'cash', 'is_supplier_refund' => '1',
            'refunded_advance_id' => $advance?->id,
        ]);
    }

    private function link($bill, PaymentVoucher $advance, float $amount)
    {
        return $this->post(route('app.bills.link-payment', $bill), ['payments' => [$advance->id => ['amount' => $amount]]]);
    }


    private function postBill(User $owner, $supplier, $warehouse, $item, string $number, string $date, int $qty, float $price): Bill
    {
        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'warehouse_id' => $warehouse->id,
            'bill_number' => $number, 'status' => 'draft', 'bill_date' => $date,
            'subtotal' => $qty * $price, 'vat_total' => 0, 'total' => $qty * $price,
        ]);
        BillItem::create(['bill_id' => $bill->id, 'item_id' => $item->id, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => $price, 'vat_rate' => 0, 'vat_amount' => 0, 'line_total' => $qty * $price]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        return $bill;
    }

    private function sell(User $owner, $client, $warehouse, $item, float $qty): Invoice
    {
        $inv = Invoice::create(['company_id' => $owner->company_id, 'client_id' => $client->id, 'warehouse_id' => $warehouse->id, 'invoice_number' => 'I-'.uniqid(), 'issue_date' => now(), 'due_date' => now()->addDays(30), 'status' => 'draft', 'type' => 'standard', 'currency' => 'SAR', 'subtotal' => $qty * 100, 'vat_total' => $qty * 15, 'total' => $qty * 115, 'discount_type' => 'fixed', 'discount_value' => 0]);
        InvoiceItem::create(['invoice_id' => $inv->id, 'item_id' => $item->id, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => 100, 'vat_rate' => 15, 'vat_amount' => $qty * 15, 'line_total' => $qty * 100]);
        $this->actingAs($owner)->post(route('app.invoices.send', $inv))->assertSessionDoesntHaveErrors();

        return $inv->fresh();
    }


    /** The customer paid up front, booked by a MANUAL journal: debit the bank, credit the customer's account. */
    private function prepay(Company $company, $client, BankAccount $bank, float $amount, ?string $date = null): JournalEntry
    {
        return app(LedgerPostingService::class)->postManual($company, 'Customer paid on account', $date ? \Carbon\Carbon::parse($date) : now()->subDays(10), [
            ['account_id' => $bank->glAccount()->id, 'debit' => $amount], ['account_id' => $client->glAccount()->id, 'credit' => $amount],
        ]);
    }

    private function creditLine(JournalEntry $entry, $client): JournalEntryLine
    {
        return $entry->lines()->where('account_id', $client->glAccount()->id)->first();
    }

    private function clientLedger($client): float
    {
        $id = $client->fresh()->glAccount()->id;

        return round((float) JournalEntryLine::where('account_id', $id)->sum('debit') - (float) JournalEntryLine::where('account_id', $id)->sum('credit'), 2);
    }

    private function entryCount(Company $company): int
    {
        return JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->count();
    }

    private function applyTo(User $owner, Invoice $invoice, array $lines)
    {
        $payload = [];
        foreach ($lines as $lineId => $amount) {
            $payload[$lineId] = ['amount' => $amount];
        }

        return $this->actingAs($owner)->post(route('app.invoices.apply-customer-balance', $invoice), ['journal_lines' => $payload]);
    }

    /** A stocked world with an invoice of $qty units at 100 + 15% VAT (115 each), already issued. */
    private function world(int $qty = 1): array
    {
        [$company, $owner, $supplier, $client, $warehouse, $item] = $this->setUpAll();
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 0]);
        $this->postBill($owner, $supplier, $warehouse, $item, 'P-1', now()->subMonth()->toDateString(), 50, 5);
        $client->glAccount(); // the customer already has its own ledger account, as yours does
        $invoice = $this->sell($owner, $client, $warehouse, $item, $qty);

        return [$company, $owner, $client, $bank, $invoice, $warehouse, $item];
    }

    public function test_a_manual_prepayment_settles_the_invoice_without_a_second_ledger_entry(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $entry = $this->prepay($company, $client, $bank, 115);
        $this->assertSame(115.00, $invoice->balanceDue());
        $this->assertSame(0.0, $this->clientLedger($client));
        $entries = $this->entryCount($company);

        $this->applyTo($owner, $invoice, [$this->creditLine($entry, $client)->id => 115])->assertSessionHasNoErrors()->assertSessionHas('status');

        $invoice = $invoice->fresh();
        $this->assertSame(0.0, $invoice->balanceDue());
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(115.00, (float) $invoice->amount_paid);
        $this->assertSame($entries, $this->entryCount($company), 'applying posts nothing');
        $this->assertSame(0.0, $this->clientLedger($client), 'the customer account is unchanged');
        $payment = $invoice->invoicePayments()->first();
        $this->assertSame('customer_balance', $payment->method);
        $this->assertSame($entry->entry_number, $payment->reference);
    }

    public function test_a_partial_apply_leaves_the_rest_due_and_the_invoice_partially_paid(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world(2); // 230
        $entry = $this->prepay($company, $client, $bank, 100);

        $this->applyTo($owner, $invoice, [$this->creditLine($entry, $client)->id => 100])->assertSessionHasNoErrors();

        $this->assertSame(130.00, $invoice->fresh()->balanceDue());
        $this->assertSame('partially_paid', $invoice->fresh()->status);
    }

    public function test_the_same_credit_cannot_be_used_twice(): void
    {
        [$company, $owner, $client, $bank, $first, $warehouse, $item] = $this->world(1);
        $second = $this->sell($owner, $client, $warehouse, $item, 1);
        $entry = $this->prepay($company, $client, $bank, 150);
        $line = $this->creditLine($entry, $client);

        $this->applyTo($owner, $first, [$line->id => 115])->assertSessionHasNoErrors();
        // 35 is all that is left of the 150 credit: asking for more is refused, not quietly trimmed.
        $this->applyTo($owner, $second, [$line->id => 115])->assertSessionHasErrors('journal_lines');
        $this->assertSame(115.00, $second->fresh()->balanceDue());
        $this->applyTo($owner, $second, [$line->id => 35])->assertSessionHasNoErrors();

        $this->assertSame(0.0, $first->fresh()->balanceDue());
        $this->assertSame(80.00, $second->fresh()->balanceDue());
    }

    public function test_it_cannot_apply_more_than_the_invoice_still_owes(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $entry = $this->prepay($company, $client, $bank, 500);

        $this->applyTo($owner, $invoice, [$this->creditLine($entry, $client)->id => 200])->assertSessionHasErrors('journal_lines');

        $this->assertSame(115.00, $invoice->fresh()->balanceDue());
        $this->assertSame(0, $invoice->invoicePayments()->count());
    }

    public function test_another_customers_credit_cannot_be_used(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $other = Client::create(['company_id' => $company->id, 'name' => 'Other customer']);
        $entry = $this->prepay($company, $other, $bank, 115);

        $this->applyTo($owner, $invoice, [$this->creditLine($entry, $other)->id => 115])->assertSessionHasErrors('journal_lines');

        $this->assertSame(115.00, $invoice->fresh()->balanceDue());
    }

    public function test_another_companys_credit_cannot_be_used(): void
    {
        // The other company is built first: once a user is signed in, account lookups are scoped to their company.
        [$company2, , , $client2] = $this->setUpAll();
        $bank2 = BankAccount::create(['company_id' => $company2->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 0]);
        $foreign = $this->prepay($company2, $client2, $bank2, 115);
        [$company, $owner, $client, $bank, $invoice] = $this->world();

        $this->applyTo($owner, $invoice, [$this->creditLine($foreign, $client2)->id => 115])->assertSessionHasErrors('journal_lines');

        $this->assertSame(115.00, $invoice->fresh()->balanceDue());
    }

    public function test_a_reversed_entry_is_not_offered_and_cannot_be_applied(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $entry = $this->prepay($company, $client, $bank, 115);
        $line = $this->creditLine($entry, $client);
        $this->actingAs($owner)->post(route('app.journals.reverse', $entry))->assertSessionHasNoErrors();

        $this->assertCount(0, app(\App\Services\Sales\ClientBalanceService::class)->candidates($client->fresh()));
        $this->applyTo($owner, $invoice, [$line->id => 115])->assertSessionHasErrors('journal_lines');
    }

    public function test_an_entry_an_invoice_relies_on_cannot_be_reversed(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $entry = $this->prepay($company, $client, $bank, 115);
        $this->applyTo($owner, $invoice, [$this->creditLine($entry, $client)->id => 115])->assertSessionHasNoErrors();
        $entries = $this->entryCount($company);

        $this->actingAs($owner)->post(route('app.journals.reverse', $entry))->assertSessionHasErrors('period');

        $this->assertSame($entries, $this->entryCount($company), 'no reversal was written');
        $this->assertSame(0.0, $invoice->fresh()->balanceDue());
    }

    public function test_removing_the_payment_frees_the_credit_and_the_invoice_is_due_again(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $entry = $this->prepay($company, $client, $bank, 115);
        $this->applyTo($owner, $invoice, [$this->creditLine($entry, $client)->id => 115])->assertSessionHasNoErrors();
        $payment = $invoice->fresh()->invoicePayments()->first();
        $entries = $this->entryCount($company);

        $this->actingAs($owner)->delete(route('app.invoices.payments.destroy', [$invoice, $payment]))->assertSessionHasNoErrors();

        $this->assertSame(115.00, $invoice->fresh()->balanceDue());
        $this->assertSame('sent', $invoice->fresh()->status);
        $this->assertSame($entries, $this->entryCount($company), 'removing it posts nothing either');
        $this->assertSame(0, \App\Models\InvoiceJournalApplication::withoutGlobalScopes()->count());
        $this->assertCount(1, app(\App\Services\Sales\ClientBalanceService::class)->candidates($client->fresh()));
        $this->actingAs($owner)->post(route('app.journals.reverse', $entry))->assertSessionHasNoErrors();
    }

    public function test_the_applied_payment_cannot_be_edited_into_a_bank_entry(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $entry = $this->prepay($company, $client, $bank, 115);
        $this->applyTo($owner, $invoice, [$this->creditLine($entry, $client)->id => 115])->assertSessionHasNoErrors();
        $payment = $invoice->fresh()->invoicePayments()->first();
        $entries = $this->entryCount($company);

        $this->actingAs($owner)->put(route('app.invoices.payments.update', [$invoice, $payment]), [
            'amount' => 115, 'paid_at' => now()->toDateString(), 'method' => 'cash', 'bank_account_id' => $bank->id,
        ])->assertSessionHasErrors('payment');

        $this->assertSame($entries, $this->entryCount($company), 'no payment entry was posted');
        $this->assertSame('customer_balance', $payment->fresh()->method);
    }

    public function test_a_credit_from_a_receipt_voucher_deposit_is_not_offered_here(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $this->actingAs($owner)->post(route('app.receipt-vouchers.store'), [
            'party_type' => 'client', 'client_id' => $client->id, 'payer_name' => 'Customer', 'date' => now()->toDateString(),
            'amount' => 300, 'method' => 'cash', 'bank_account_id' => $bank->id, 'is_customer_deposit' => 1,
        ]);

        $this->assertCount(0, app(\App\Services\Sales\ClientBalanceService::class)->candidates($client->fresh()));
    }

    public function test_a_draft_or_foreign_currency_invoice_cannot_be_settled(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $entry = $this->prepay($company, $client, $bank, 500);
        $line = $this->creditLine($entry, $client);
        $invoice->forceFill(['status' => 'draft'])->save();
        $this->applyTo($owner, $invoice->fresh(), [$line->id => 115])->assertSessionHasErrors('journal_lines');

        $invoice->forceFill(['status' => 'sent', 'currency' => 'USD', 'exchange_rate' => 3.75])->save();
        $this->applyTo($owner, $invoice->fresh(), [$line->id => 115])->assertSessionHasErrors('journal_lines');

        $this->assertSame(0, $invoice->invoicePayments()->count());
    }

    public function test_the_invoice_page_offers_the_panel_only_when_there_is_a_credit_to_apply(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))->assertOk()->assertDontSee('apply-customer-balance-panel', false);

        $entry = $this->prepay($company, $client, $bank, 115);
        $this->actingAs($owner)->get(route('app.invoices.show', $invoice))->assertOk()->assertSee('apply-customer-balance-panel', false)->assertSee($entry->entry_number);
    }

    public function test_wiping_the_manual_journal_entries_does_not_fail_on_the_back_link(): void
    {
        [$company, $owner, $client, $bank, $invoice] = $this->world();
        $entry = $this->prepay($company, $client, $bank, 115);
        $this->applyTo($owner, $invoice, [$this->creditLine($entry, $client)->id => 115])->assertSessionHasNoErrors();

        JournalEntry::withoutGlobalScopes()->whereKey($entry->id)->delete();

        $application = \App\Models\InvoiceJournalApplication::withoutGlobalScopes()->first();
        $this->assertNotNull($application, 'the payment on the invoice is kept');
        $this->assertNull($application->journal_entry_line_id, 'only the back-link is cleared');
        $this->assertSame(0.0, $invoice->fresh()->balanceDue());
    }
}
