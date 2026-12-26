<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Client;
use App\Models\Company;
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

class CreditNoteStockReturnTest extends TestCase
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

    public function test_without_the_tick_nothing_changes(): void
    {
        [$c, $u, $inv, $line, $item, $wh] = $this->setup2();
        $this->post(route('app.credit-notes.store'), $this->payload($inv, $line, 1))->assertSessionHasNoErrors();
        $this->assertSame(7.0, $this->stock($item, $wh));
        $cn = CreditNote::withoutGlobalScopes()->first();
        $this->assertFalse((bool) $cn->stock_returned);
        $this->assertEqualsWithDelta(0.0, (float) $cn->stock_return_cost, 0.001);
    }

    public function test_return_stock_restocks_and_reverses_cogs_in_a_balanced_entry(): void
    {
        [$c, $u, $inv, $line, $item, $wh] = $this->setup2();
        $this->post(route('app.credit-notes.store'), $this->payload($inv, $line, 2, ['return_stock' => 1]))->assertSessionHasNoErrors();

        $this->assertSame(9.0, $this->stock($item, $wh));
        $cn = CreditNote::withoutGlobalScopes()->first();
        $this->assertTrue((bool) $cn->stock_returned);
        $this->assertEqualsWithDelta(120.0, (float) $cn->stock_return_cost, 0.01);

        $je = JournalEntry::withoutGlobalScopes()->where('source_type', 'credit_note')->where('source_id', $cn->id)->first();
        $this->assertEqualsWithDelta((float) $je->lines->sum('debit'), (float) $je->lines->sum('credit'), 0.01);
        $inv = AccountMapping::resolve($c->id, 'INVENTORY_ASSET');
        $cogs = AccountMapping::resolve($c->id, 'COGS_DEFAULT');
        $this->assertEqualsWithDelta(120.0, (float) $je->lines->where('account_id', $inv->id)->sum('debit'), 0.01);
        $this->assertEqualsWithDelta(120.0, (float) $je->lines->where('account_id', $cogs->id)->sum('credit'), 0.01);
    }

    public function test_cannot_return_more_stock_than_the_invoice_sold(): void
    {
        [$c, $u, $inv, $line, $item, $wh] = $this->setup2();
        $this->post(route('app.credit-notes.store'), $this->payload($inv, $line, 2, ['return_stock' => 1]))->assertSessionHasNoErrors();
        // Invoice sold 3; 2 already returned; another 2 would be 4.
        $this->post(route('app.credit-notes.store'), $this->payload($inv->fresh(), $line, 2, ['return_stock' => 1]))->assertSessionHasErrors('items');
        $this->assertSame(9.0, $this->stock($item, $wh));
        $this->assertSame(1, CreditNote::withoutGlobalScopes()->count());
    }

    public function test_voiding_takes_the_goods_back_out(): void
    {
        [$c, $u, $inv, $line, $item, $wh] = $this->setup2();
        $this->post(route('app.credit-notes.store'), $this->payload($inv, $line, 2, ['return_stock' => 1]));
        $cn = CreditNote::withoutGlobalScopes()->first();
        $this->post(route('app.credit-notes.void', $cn))->assertSessionHasNoErrors();
        $this->assertSame(7.0, $this->stock($item, $wh));
        $this->assertSame('void', $cn->fresh()->status);
    }

    public function test_requested_return_on_invoice_without_stock_movement_is_refused(): void
    {
        [$c, $u, $inv, $line, $item, $wh] = $this->setup2();
        $inv->forceFill(['stock_deducted' => false])->save();
        $this->post(route('app.credit-notes.store'), $this->payload($inv, $line, 1, ['return_stock' => 1]))->assertSessionHasErrors('items');
        $this->assertSame(0, CreditNote::withoutGlobalScopes()->count());
    }

    public function test_fifo_returned_units_open_a_layer_and_void_closes_it(): void
    {
        [$c, $u, $inv, $line, $item, $wh] = $this->setup2('fifo');
        $this->post(route('app.credit-notes.store'), $this->payload($inv, $line, 1, ['return_stock' => 1]))->assertSessionHasNoErrors();
        $cn = CreditNote::withoutGlobalScopes()->first();
        $layer = InventoryCostLayer::withoutGlobalScopes()->where('credit_note_id', $cn->id)->first();
        $this->assertNotNull($layer);
        $this->assertEqualsWithDelta(1.0, (float) $layer->quantity_remaining, 0.001);

        $this->post(route('app.credit-notes.void', $cn));
        $this->assertEqualsWithDelta(0.0, (float) $layer->fresh()->quantity_remaining, 0.001);
    }

    public function test_form_offers_the_option_only_when_stock_was_taken(): void
    {
        [$c, $u, $inv] = $this->setup2();
        $this->get(route('app.credit-notes.create', ['invoice_id' => $inv->id]))->assertOk()->assertSee('Return the credited goods to stock');
        $inv->forceFill(['stock_deducted' => false])->save();
        $this->get(route('app.credit-notes.create', ['invoice_id' => $inv->id]))->assertOk()->assertDontSee('Return the credited goods to stock');
    }

    public function test_an_invoice_with_an_issued_credit_note_cannot_be_cancelled(): void
    {
        [$c, $u, $inv, $line, $item, $wh] = $this->setup2();
        $c->update(['zatca_integration_mode' => 'disabled']);
        $this->post(route('app.credit-notes.store'), $this->payload($inv, $line, 2, ['return_stock' => 1]))->assertSessionHasNoErrors();

        $this->post(route('app.invoices.cancel', $inv->fresh()))->assertSessionHasErrors('invoice');

        $this->assertSame('sent', $inv->fresh()->status);
        $this->assertSame(9.0, $this->stock($item, $wh));
    }

    public function test_once_the_credit_note_is_voided_the_invoice_can_be_cancelled_without_double_counting(): void
    {
        [$c, $u, $inv, $line, $item, $wh] = $this->setup2();
        $c->update(['zatca_integration_mode' => 'disabled']);
        $this->post(route('app.credit-notes.store'), $this->payload($inv, $line, 2, ['return_stock' => 1]))->assertSessionHasNoErrors();
        $cn = CreditNote::withoutGlobalScopes()->first();
        $this->post(route('app.credit-notes.void', $cn))->assertSessionHasNoErrors();

        $this->post(route('app.invoices.cancel', $inv->fresh()))->assertSessionDoesntHaveErrors();

        $this->assertSame('cancelled', $inv->fresh()->status);
        $this->assertSame(10.0, $this->stock($item, $wh));   // 7 on hand + the 3 the invoice had taken
    }

    public function test_an_invoice_with_no_credit_note_still_cancels(): void
    {
        [$c, $u, $inv, $line, $item, $wh] = $this->setup2();
        $c->update(['zatca_integration_mode' => 'disabled']);

        $this->post(route('app.invoices.cancel', $inv->fresh()))->assertSessionDoesntHaveErrors();

        $this->assertSame('cancelled', $inv->fresh()->status);
    }
}
