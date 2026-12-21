<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\BankAccount;
use App\Models\DebitNote;
use App\Models\ReceiptVoucher;
use App\Models\CreditNote;
use App\Models\InventoryCostLayer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\LedgerPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DebitNoteBalanceTest extends TestCase
{
    use RefreshDatabase;

    private function setup2(string $costing = 'standard'): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'inventory_costing_method' => $costing]);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);

        $wh = Warehouse::create(['company_id' => $c->id, 'code' => 'MAIN', 'name' => 'Main', 'is_default' => true]);
        $item = Item::create(['company_id' => $c->id, 'name' => 'Widget', 'sku' => 'W1', 'unit_price' => 100, 'purchase_price' => 60, 'vat_rate' => 15, 'track_inventory' => true, 'is_active' => true]);
        ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $wh->id, 'quantity' => 7]); // 10 sold, 3 left… set below

        $client = Client::create(['company_id' => $c->id, 'name' => 'Cl', 'email' => 'a@example.com']);
        $invoice = Invoice::create([
            'company_id' => $c->id, 'client_id' => $client->id, 'invoice_number' => 'INV-1', 'status' => 'sent', 'type' => 'standard',
            'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(10)->toDateString(), 'warehouse_id' => $wh->id, 'stock_deducted' => true,
        ]);
        $line = new InvoiceItem(['item_id' => $item->id, 'description' => 'Widget', 'quantity' => 3, 'unit_price' => 100, 'vat_rate' => 15, 'sort_order' => 0]);
        $line->recalculate();
        $invoice->items()->save($line);
        $invoice->recalculateTotals();
        app(LedgerPostingService::class)->postInvoiceIssued($invoice->fresh());

        return [$c, $u, $invoice->fresh(), $line, $item, $wh];
    }

    private function payload(Invoice $inv, InvoiceItem $line, float $qty, array $extra = []): array
    {
        return array_merge([
            'invoice_id' => $inv->id, 'issue_date' => now()->toDateString(), 'reason_type' => 'returned_goods',
            'items' => [['invoice_item_id' => $line->id, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => 100, 'vat_rate' => 15]],
        ], $extra);
    }

    private function stock(Item $i, Warehouse $w): float
    {
        return (float) ItemStock::where('item_id', $i->id)->where('warehouse_id', $w->id)->value('quantity');
    }

    private function receive(Invoice $inv, BankAccount $bank, float $amount, array $extra = [])
    {
        return $this->post(route('app.receipt-vouchers.store'), array_merge([
            'party_type' => 'customer', 'client_id' => $inv->client_id, 'payer_name' => 'Cl', 'bank_account_id' => $bank->id,
            'date' => now()->toDateString(), 'method' => 'cash', 'amount' => $amount, 'invoice_id' => $inv->id,
        ], $extra));
    }

    private function bank(Company $c): BankAccount
    {
        return BankAccount::create(['company_id' => $c->id, 'name' => 'Main', 'bank_name' => 'Bank', 'type' => 'bank', 'is_active' => true]);
    }

    private function debit(Invoice $inv, float $price = 100)
    {
        return $this->post(route('app.debit-notes.store'), [
            'invoice_id' => $inv->id, 'issue_date' => now()->toDateString(),
            'items' => [['description' => 'Extra', 'quantity' => 1, 'unit_price' => $price, 'vat_rate' => 15]],
        ]);
    }

    public function test_an_issued_debit_note_adds_to_what_the_invoice_owes(): void
    {
        [$c, $u, $inv] = $this->setup2();   // 345

        $this->debit($inv)->assertSessionHasNoErrors();   // 100 + 15 VAT

        $this->assertSame(460.0, $inv->fresh()->balanceDue());
    }

    public function test_voiding_the_debit_note_takes_it_off_again(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $this->debit($inv)->assertSessionHasNoErrors();

        $this->post(route('app.debit-notes.void', DebitNote::firstOrFail()))->assertSessionDoesntHaveErrors();

        $this->assertSame(345.0, $inv->fresh()->balanceDue());
    }

    public function test_the_receivables_aging_matches_the_ledger_with_a_debit_note(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $this->debit($inv)->assertSessionHasNoErrors();

        $r = $this->get(route('app.reports.aging', ['type' => 'receivables']));

        $this->assertSame(460.0, round((float) $r->viewData('totals')['total'], 2));
    }

    public function test_the_customer_can_pay_the_invoice_and_the_debit_note_together(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);
        $this->debit($inv)->assertSessionHasNoErrors();

        $this->receive($inv->fresh(), $bank, 461)->assertSessionHasErrors('amount');   // still more than is owed
        $this->receive($inv->fresh(), $bank, 460)->assertSessionDoesntHaveErrors();

        $this->assertSame(0.0, $inv->fresh()->balanceDue());
        $this->assertSame('paid', $inv->fresh()->status);
    }

    public function test_a_debit_note_reopens_a_paid_invoice_and_voiding_it_closes_it_again(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);
        $this->receive($inv, $bank, 345)->assertSessionDoesntHaveErrors();
        $this->assertSame('paid', $inv->fresh()->status);

        $this->debit($inv->fresh())->assertSessionHasNoErrors();
        $this->assertSame('partially_paid', $inv->fresh()->status);
        $this->assertSame(115.0, $inv->fresh()->balanceDue());

        $this->post(route('app.debit-notes.void', DebitNote::firstOrFail()))->assertSessionDoesntHaveErrors();
        $this->assertSame('paid', $inv->fresh()->status);
    }

    public function test_paying_off_the_debit_note_after_the_invoice_was_paid_settles_it(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);
        $this->receive($inv, $bank, 345)->assertSessionDoesntHaveErrors();
        $this->debit($inv->fresh())->assertSessionHasNoErrors();

        $this->receive($inv->fresh(), $bank, 115)->assertSessionDoesntHaveErrors();

        $this->assertSame('paid', $inv->fresh()->status);
        $this->assertSame(0.0, $inv->fresh()->balanceDue());
    }
}
