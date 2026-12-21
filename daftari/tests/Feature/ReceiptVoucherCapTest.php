<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
use App\Models\BankAccount;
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

class ReceiptVoucherCapTest extends TestCase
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

    public function test_a_receipt_above_what_is_still_owed_is_refused_and_leaves_nothing_behind(): void
    {
        [$c, $u, $inv] = $this->setup2();   // 345 owed
        $bank = $this->bank($c);
        $entriesBefore = JournalEntry::count();

        $this->receive($inv, $bank, 345.02)->assertSessionHasErrors('amount');

        $this->assertSame(0, ReceiptVoucher::count());
        $this->assertSame(0.0, (float) $inv->fresh()->amount_paid);
        $this->assertSame('sent', $inv->fresh()->status);
        $this->assertSame($entriesBefore, JournalEntry::count());
    }

    public function test_the_exact_balance_is_accepted_and_then_nothing_more_can_be_received(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);

        $this->receive($inv, $bank, 345)->assertSessionDoesntHaveErrors();
        $this->assertSame('paid', $inv->fresh()->status);

        $this->receive($inv->fresh(), $bank, 5)->assertSessionHasErrors('amount');
        $this->assertSame(1, ReceiptVoucher::count());
    }

    public function test_part_receipts_add_up_to_the_balance_and_no_further(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);

        $this->receive($inv, $bank, 200)->assertSessionDoesntHaveErrors();
        $this->receive($inv->fresh(), $bank, 145.01)->assertSessionDoesntHaveErrors();   // inside the 0.01 rounding allowance
        $this->receive($inv->fresh(), $bank, 1)->assertSessionHasErrors('amount');
    }

    public function test_the_cap_is_the_balance_after_a_credit_note(): void
    {
        [$c, $u, $inv, $line] = $this->setup2();
        $bank = $this->bank($c);
        $this->post(route('app.credit-notes.store'), $this->payload($inv, $line, 1))->assertSessionHasNoErrors();   // 115 credited, 230 left

        $this->receive($inv->fresh(), $bank, 231)->assertSessionHasErrors('amount');
        $this->receive($inv->fresh(), $bank, 230)->assertSessionDoesntHaveErrors();
    }

    public function test_an_allocation_above_its_invoice_balance_is_refused(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);

        $this->receive($inv, $bank, 900, ['invoice_id' => null, 'allocations' => [['invoice_id' => $inv->id, 'amount' => 900]]])
            ->assertSessionHasErrors('allocations');
        $this->assertSame(0.0, (float) $inv->fresh()->amount_paid);
        $this->assertSame(0, ReceiptVoucher::count());
    }

    public function test_two_allocation_rows_on_one_invoice_are_checked_together(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);

        $this->receive($inv, $bank, 400, ['invoice_id' => null, 'allocations' => [
            ['invoice_id' => $inv->id, 'amount' => 200], ['invoice_id' => $inv->id, 'amount' => 200],
        ]])->assertSessionHasErrors('allocations');

        $this->receive($inv, $bank, 345, ['invoice_id' => null, 'allocations' => [
            ['invoice_id' => $inv->id, 'amount' => 200], ['invoice_id' => $inv->id, 'amount' => 145],
        ]])->assertSessionDoesntHaveErrors();
        $this->assertSame('paid', $inv->fresh()->status);
    }

    public function test_a_customer_deposit_is_not_capped(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);

        $this->receive($inv, $bank, 5000, ['invoice_id' => null, 'is_customer_deposit' => 1])->assertSessionDoesntHaveErrors();

        $this->assertSame(1, ReceiptVoucher::count());
        $this->assertSame(0.0, (float) $inv->fresh()->amount_paid);
    }

    public function test_editing_a_receipt_is_capped_but_may_use_its_own_payment(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);
        $this->receive($inv, $bank, 300)->assertSessionDoesntHaveErrors();
        $voucher = ReceiptVoucher::firstOrFail();
        $payload = fn (float $amount) => [
            'party_type' => 'customer', 'client_id' => $inv->client_id, 'payer_name' => 'Cl', 'bank_account_id' => $bank->id,
            'date' => now()->toDateString(), 'method' => 'cash', 'amount' => $amount, 'invoice_id' => $inv->id,
        ];

        $this->put(route('app.receipt-vouchers.update', $voucher), $payload(345))->assertSessionDoesntHaveErrors();
        $this->assertSame(345.0, (float) $inv->fresh()->amount_paid);

        $this->put(route('app.receipt-vouchers.update', $voucher->fresh()), $payload(346))->assertSessionHasErrors('amount');
        $this->assertSame(345.0, (float) $inv->fresh()->amount_paid);   // the refused edit rolled back; the old payment is still there
    }

    public function test_a_receipt_waiting_for_approval_is_checked_when_created_and_again_when_approved(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $bank = $this->bank($c);
        $c->update(['receipt_voucher_approval_threshold' => 1]);
        $u = $u->fresh();   // the logged-in user still holds the company as it was before the threshold
        $this->actingAs($u);
        $approver = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);

        $this->receive($inv, $bank, 500)->assertSessionHasErrors('amount');   // refused up front
        $this->assertSame(0, ReceiptVoucher::count());

        $this->receive($inv, $bank, 200)->assertSessionDoesntHaveErrors();
        $this->receive($inv, $bank, 200)->assertSessionDoesntHaveErrors();    // each fits alone, so both wait
        [$first, $second] = [ReceiptVoucher::orderBy('id')->first(), ReceiptVoucher::orderByDesc('id')->first()];
        $this->assertSame('pending_approval', $first->status);

        $this->actingAs($approver)->post(route('app.receipt-vouchers.approve', $first))->assertSessionDoesntHaveErrors();
        $this->actingAs($approver)->post(route('app.receipt-vouchers.approve', $second))->assertSessionHasErrors('amount');

        $this->assertSame('pending_approval', $second->fresh()->status);   // still waiting, nothing posted
        $this->assertSame(200.0, (float) $inv->fresh()->amount_paid);
    }
}
