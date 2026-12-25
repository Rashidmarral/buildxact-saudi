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

class SupplierBalanceApplicationTest extends TestCase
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


    private function vatBill(User $owner, $supplier, string $number, float $total = 61200.00): Bill
    {
        $net = round($total / 1.15, 2);
        $vat = round($total - $net, 2);
        $bill = Bill::create([
            'company_id' => $owner->company_id, 'supplier_id' => $supplier->id, 'bill_number' => $number, 'status' => 'draft', 'bill_date' => now()->toDateString(),
            'subtotal' => $net, 'vat_total' => $vat, 'total' => $total,
        ]);
        BillItem::create(['bill_id' => $bill->id, 'description' => 'Maintenance services', 'quantity' => 1, 'unit_price' => $net, 'vat_rate' => 15, 'vat_amount' => $vat, 'line_total' => $net]);
        $this->actingAs($owner)->post(route('app.bills.post', $bill))->assertSessionDoesntHaveErrors();

        return $bill->fresh();
    }

    /** Pays the supplier through a MANUAL journal entry — debit the supplier, credit the bank — as the user did. */
    private function prepay(Company $company, Supplier $supplier, BankAccount $bank, float $amount, ?string $date = null): JournalEntry
    {
        return app(LedgerPostingService::class)->postManual($company, 'Paid supplier on account', $date ? \Carbon\Carbon::parse($date) : now()->subMonths(2), [
            ['account_id' => $supplier->glAccount()->id, 'debit' => $amount], ['account_id' => $bank->glAccount()->id, 'credit' => $amount],
        ]);
    }

    private function debitLine(JournalEntry $entry, Supplier $supplier): JournalEntryLine
    {
        return $entry->lines()->where('account_id', $supplier->glAccount()->id)->first();
    }

    private function ledgerOf(Supplier $supplier): float
    {
        $id = $supplier->fresh()->glAccount()->id;

        return round((float) JournalEntryLine::where('account_id', $id)->sum('debit') - (float) JournalEntryLine::where('account_id', $id)->sum('credit'), 2);
    }

    private function entryCount(Company $company): int
    {
        return JournalEntry::withoutGlobalScopes()->where('company_id', $company->id)->count();
    }

    private function apply(User $owner, Bill $bill, array $lines)
    {
        $payload = [];
        foreach ($lines as $lineId => $amount) {
            $payload[$lineId] = ['amount' => $amount];
        }

        return $this->actingAs($owner)->post(route('app.bills.apply-supplier-balance', $bill), ['journal_lines' => $payload]);
    }

    private function world(): array
    {
        [$company, $owner, $supplier] = $this->setUpAll();
        $bank = BankAccount::create(['company_id' => $company->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 500000]);

        return [$company, $owner, $supplier, $bank];
    }

    public function test_a_manual_prepayment_settles_the_bill_without_a_second_ledger_entry(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $bill = $this->vatBill($owner, $supplier, 'SUP-1');
        $this->assertSame(61200.00, $bill->balanceDue());
        $entries = $this->entryCount($company);

        $this->apply($owner, $bill, [$this->debitLine($entry, $supplier)->id => 61200])->assertSessionHasNoErrors()->assertSessionHas('status');

        $bill = $bill->fresh();
        $this->assertSame(0.0, $bill->balanceDue());
        $this->assertSame(61200.00, (float) $bill->amount_paid);
        $this->assertSame($entries, $this->entryCount($company), 'applying posts nothing');
        $this->assertSame(0.0, $this->ledgerOf($supplier), 'the supplier account nets to zero');
        $payment = $bill->billPayments()->first();
        $this->assertSame('supplier_balance', $payment->method);
        $this->assertSame($entry->entry_number, $payment->reference);
    }

    public function test_the_bill_records_input_vat_once_when_it_is_posted(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $this->prepay($company, $supplier, $bank, 61200);
        $this->vatBill($owner, $supplier, 'SUP-1');
        $vatIn = AccountMapping::resolve($company->id, 'VAT_INPUT');

        $this->assertSame(7982.61, round((float) JournalEntryLine::where('account_id', $vatIn->id)->sum('debit'), 2));
    }

    public function test_a_partial_apply_leaves_the_rest_due(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $bill = $this->vatBill($owner, $supplier, 'SUP-1', 70000);
        $line = $this->debitLine($entry, $supplier);

        $this->apply($owner, $bill, [$line->id => 61200])->assertSessionHasNoErrors();

        $this->assertSame(8800.00, $bill->fresh()->balanceDue());
        $this->assertSame(-8800.00, $this->ledgerOf($supplier), 'we still owe the supplier 8,800');
    }

    public function test_the_same_debit_cannot_be_used_twice(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $line = $this->debitLine($entry, $supplier);
        $first = $this->vatBill($owner, $supplier, 'SUP-1', 40000);
        $second = $this->vatBill($owner, $supplier, 'SUP-2', 40000);

        $this->apply($owner, $first, [$line->id => 40000])->assertSessionHasNoErrors();
        // 21,200 is all that is left of the 61,200 debit: asking for more is refused, not quietly trimmed.
        $this->apply($owner, $second, [$line->id => 30000])->assertSessionHasErrors('journal_lines');
        $this->assertSame(40000.00, $second->fresh()->balanceDue());
        $this->apply($owner, $second, [$line->id => 21200])->assertSessionHasNoErrors();

        $this->assertSame(0.0, $first->fresh()->balanceDue());
        $this->assertSame(18800.00, $second->fresh()->balanceDue());
        $third = $this->vatBill($owner, $supplier, 'SUP-3', 5000);
        $this->apply($owner, $third, [$line->id => 5000])->assertSessionHasErrors('journal_lines');
        $this->assertSame(5000.00, $third->fresh()->balanceDue());
    }

    public function test_it_cannot_apply_more_than_the_bill_still_owes(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $bill = $this->vatBill($owner, $supplier, 'SUP-1', 10000);

        $this->apply($owner, $bill, [$this->debitLine($entry, $supplier)->id => 20000])->assertSessionHasErrors('journal_lines');

        $this->assertSame(10000.00, $bill->fresh()->balanceDue());
        $this->assertSame(0, $bill->billPayments()->count());
    }

    public function test_another_suppliers_debit_cannot_be_used(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $other = \App\Models\Supplier::create(['company_id' => $company->id, 'name' => 'Other supplier']);
        $entry = $this->prepay($company, $other, $bank, 5000);
        $bill = $this->vatBill($owner, $supplier, 'SUP-1', 5000);

        $this->apply($owner, $bill, [$this->debitLine($entry, $other)->id => 5000])->assertSessionHasErrors('journal_lines');

        $this->assertSame(5000.00, $bill->fresh()->balanceDue());
    }

    public function test_another_companys_debit_cannot_be_used(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        [$company2, , $supplier2] = $this->setUpAll();
        $bank2 = BankAccount::create(['company_id' => $company2->id, 'name' => 'Main', 'type' => 'bank', 'currency' => 'SAR', 'is_active' => true, 'opening_balance' => 500000]);
        $foreign = $this->prepay($company2, $supplier2, $bank2, 9000);
        $bill = $this->vatBill($owner, $supplier, 'SUP-1', 9000);

        $this->apply($owner, $bill, [$this->debitLine($foreign, $supplier2)->id => 9000])->assertSessionHasErrors('journal_lines');

        $this->assertSame(9000.00, $bill->fresh()->balanceDue());
    }

    public function test_a_reversed_entry_is_not_offered_and_cannot_be_applied(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $line = $this->debitLine($entry, $supplier);
        $this->actingAs($owner)->post(route('app.journals.reverse', $entry))->assertSessionHasNoErrors();
        $bill = $this->vatBill($owner, $supplier, 'SUP-1');

        $this->assertCount(0, app(\App\Services\Purchases\SupplierBalanceService::class)->candidates($supplier->fresh()));
        $this->apply($owner, $bill, [$line->id => 61200])->assertSessionHasErrors('journal_lines');
    }

    public function test_an_entry_a_bill_relies_on_cannot_be_reversed(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $bill = $this->vatBill($owner, $supplier, 'SUP-1');
        $this->apply($owner, $bill, [$this->debitLine($entry, $supplier)->id => 61200])->assertSessionHasNoErrors();
        $entries = $this->entryCount($company);

        $this->actingAs($owner)->post(route('app.journals.reverse', $entry))->assertSessionHasErrors('period');

        $this->assertSame($entries, $this->entryCount($company), 'no reversal was written');
        $this->assertSame(0.0, $bill->fresh()->balanceDue());
    }

    public function test_removing_the_payment_frees_the_debit_and_the_entry_can_be_reversed_again(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $line = $this->debitLine($entry, $supplier);
        $bill = $this->vatBill($owner, $supplier, 'SUP-1');
        $this->apply($owner, $bill, [$line->id => 61200])->assertSessionHasNoErrors();
        $payment = $bill->fresh()->billPayments()->first();

        $this->actingAs($owner)->delete(route('app.bills.payments.destroy', [$bill, $payment]))->assertSessionHasNoErrors();

        $this->assertSame(61200.00, $bill->fresh()->balanceDue());
        $this->assertSame(0, \App\Models\BillJournalApplication::withoutGlobalScopes()->count());
        $this->assertCount(1, app(\App\Services\Purchases\SupplierBalanceService::class)->candidates($supplier->fresh()));
        $this->actingAs($owner)->post(route('app.journals.reverse', $entry))->assertSessionHasNoErrors();
    }

    public function test_a_debit_from_a_payment_voucher_is_not_offered_here(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $this->advance($owner, $supplier, $bank, 5000);

        $this->assertCount(0, app(\App\Services\Purchases\SupplierBalanceService::class)->candidates($supplier->fresh()));
    }

    public function test_a_draft_bill_cannot_be_settled(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 5000);
        $draft = Bill::create(['company_id' => $company->id, 'supplier_id' => $supplier->id, 'bill_number' => 'D-1', 'status' => 'draft', 'bill_date' => now()->toDateString(), 'subtotal' => 5000, 'vat_total' => 0, 'total' => 5000]);

        $this->apply($owner, $draft, [$this->debitLine($entry, $supplier)->id => 5000])->assertSessionHasErrors('journal_lines');

        $this->assertSame(0, $draft->billPayments()->count());
    }

    public function test_the_bill_page_offers_the_panel_only_when_there_is_a_debit_to_apply(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $bill = $this->vatBill($owner, $supplier, 'SUP-1');
        $this->actingAs($owner)->get(route('app.bills.show', $bill))->assertOk()->assertDontSee('apply-balance-panel', false);

        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $this->actingAs($owner)->get(route('app.bills.show', $bill))->assertOk()->assertSee('apply-balance-panel', false)->assertSee($entry->entry_number);
    }

    public function test_a_bill_with_a_supplier_balance_payment_cannot_be_voided(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $bill = $this->vatBill($owner, $supplier, 'SUP-1');
        $this->apply($owner, $bill, [$this->debitLine($entry, $supplier)->id => 61200])->assertSessionHasNoErrors();

        $this->actingAs($owner)->post(route('app.bills.void', $bill), ['reason' => 'test'])->assertSessionHasErrors('bill');

        $this->assertSame('posted', $bill->fresh()->status);
    }

    public function test_wiping_the_manual_journal_entries_does_not_fail_on_the_back_link(): void
    {
        [$company, $owner, $supplier, $bank] = $this->world();
        $entry = $this->prepay($company, $supplier, $bank, 61200);
        $bill = $this->vatBill($owner, $supplier, 'SUP-1');
        $this->apply($owner, $bill, [$this->debitLine($entry, $supplier)->id => 61200])->assertSessionHasNoErrors();

        // What the admin "wipe manual journal entries" tool does: delete the entry outright.
        JournalEntry::withoutGlobalScopes()->whereKey($entry->id)->delete();

        $application = \App\Models\BillJournalApplication::withoutGlobalScopes()->first();
        $this->assertNotNull($application, 'the payment on the bill is kept');
        $this->assertNull($application->journal_entry_line_id, 'only the back-link is cleared');
        $this->assertSame(0.0, $bill->fresh()->balanceDue());
    }
}
