<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\JournalEntry;
use App\Models\PosRegister;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Pos\PosSaleService;
use App\Services\Pos\PosShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosReturnTest extends TestCase
{
    use RefreshDatabase;

    private function sale(int $qty = 3): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);

        $wh = Warehouse::create(['company_id' => $c->id, 'code' => 'MAIN', 'name' => 'Main', 'is_default' => true]);
        $reg = PosRegister::create(['company_id' => $c->id, 'name' => 'Till 1', 'warehouse_id' => $wh->id]);
        $item = Item::create(['company_id' => $c->id, 'name' => 'Widget', 'sku' => 'W1', 'unit_price' => 100, 'purchase_price' => 60, 'vat_rate' => 15, 'track_inventory' => true, 'is_active' => true]);
        ItemStock::create(['item_id' => $item->id, 'warehouse_id' => $wh->id, 'quantity' => 10]);

        $shift = app(PosShiftService::class)->open($reg, 500);
        $ledger = app(LedgerPostingService::class);
        $total = round($qty * 100 * 1.15, 2);
        $sale = app(PosSaleService::class)->checkout($shift, [['item_id' => $item->id, 'quantity' => $qty]], [['method' => 'cash', 'amount' => $total]], null, $ledger);

        return [$c, $u, $sale, $item, $wh, $shift, $ledger];
    }

    private function stock(Item $item, Warehouse $wh): float
    {
        return (float) ItemStock::where('item_id', $item->id)->where('warehouse_id', $wh->id)->value('quantity');
    }

    public function test_partial_return_restocks_refunds_and_issues_balanced_credit_note(): void
    {
        [$c, $u, $sale, $item, $wh, $shift] = $this->sale(3);
        $this->assertSame(7.0, $this->stock($item, $wh));
        $line = $sale->items->first();

        $this->post(route('app.pos.returns.store', $sale), ['quantities' => [$line->id => 1], 'refund_method' => 'cash', 'reason' => 'Faulty'])
            ->assertSessionHasNoErrors()->assertRedirect(route('app.pos.sales.show', $sale));

        $this->assertSame(8.0, $this->stock($item, $wh));
        $ret = PosReturn::withoutGlobalScopes()->first();
        $this->assertEqualsWithDelta(115.0, (float) $ret->total, 0.01);

        $cn = CreditNote::withoutGlobalScopes()->find($ret->credit_note_id);
        $this->assertEqualsWithDelta(100.0, (float) $cn->subtotal, 0.01);
        $this->assertEqualsWithDelta(15.0, (float) $cn->vat_total, 0.01);

        $je = JournalEntry::withoutGlobalScopes()->where('source_type', 'credit_note')->where('source_id', $cn->id)->first();
        $this->assertNotNull($je);
        $this->assertEqualsWithDelta((float) $je->lines->sum('debit'), (float) $je->lines->sum('credit'), 0.01);

        $byCode = fn (string $code) => $je->lines->first(fn ($l) => $l->account?->code === $code);
        $this->assertEqualsWithDelta(60.0, (float) $je->lines->sum(fn ($l) => $l->account?->code === (AccountMapping::resolve($c->id, 'INVENTORY_ASSET')?->code) ? $l->debit : 0), 0.01);
        $this->assertEqualsWithDelta(60.0, (float) $je->lines->sum(fn ($l) => $l->account?->code === (AccountMapping::resolve($c->id, 'COGS_DEFAULT')?->code) ? $l->credit : 0), 0.01);
        $this->assertEqualsWithDelta(115.0, (float) $je->lines->sum(fn ($l) => $l->account?->code === (AccountMapping::resolve($c->id, 'DEFAULT_CASH')?->code) ? $l->credit : 0), 0.01);

        // Cash refunded reduces the drawer the shift expects.
        $this->assertEqualsWithDelta(115.0, $shift->fresh()->cashRefundsTotal(), 0.01);
    }

    public function test_cannot_return_more_than_sold_in_total(): void
    {
        [$c, $u, $sale, $item, $wh] = $this->sale(2);
        $line = $sale->items->first();

        $this->post(route('app.pos.returns.store', $sale), ['quantities' => [$line->id => 2], 'refund_method' => 'cash'])->assertSessionHasNoErrors();
        $this->post(route('app.pos.returns.store', $sale), ['quantities' => [$line->id => 1], 'refund_method' => 'cash'])->assertSessionHasErrors('return');
        $this->assertSame(10.0, $this->stock($item, $wh));
        $this->assertSame(1, PosReturn::withoutGlobalScopes()->count());
    }

    public function test_return_needs_an_open_shift(): void
    {
        [$c, $u, $sale, $item, $wh, $shift] = $this->sale(2);
        app(PosShiftService::class)->close($shift, 700);
        $line = $sale->items->first();

        $this->post(route('app.pos.returns.store', $sale), ['quantities' => [$line->id => 1], 'refund_method' => 'cash'])->assertSessionHasErrors('return');
        $this->assertSame(0, PosReturn::withoutGlobalScopes()->count());
    }

    public function test_sale_with_returns_cannot_be_voided_and_return_credit_note_cannot_be_voided(): void
    {
        [$c, $u, $sale, $item, $wh] = $this->sale(2);
        $line = $sale->items->first();
        $this->post(route('app.pos.returns.store', $sale), ['quantities' => [$line->id => 1], 'refund_method' => 'cash'])->assertSessionHasNoErrors();

        $this->post(route('app.pos.sales.void', $sale), ['void_reason' => 'oops'])->assertSessionHasErrors('sale');
        $cn = CreditNote::withoutGlobalScopes()->first();
        $this->post(route('app.credit-notes.void', $cn))->assertSessionHasErrors('credit_note');
        $this->assertSame('issued', $cn->fresh()->status);
    }

    public function test_return_form_renders_and_zero_quantities_rejected(): void
    {
        [$c, $u, $sale] = $this->sale(2);
        $this->get(route('app.pos.returns.create', $sale))->assertOk()->assertSee('Widget');
        $line = $sale->items->first();
        $this->post(route('app.pos.returns.store', $sale), ['quantities' => [$line->id => 0], 'refund_method' => 'cash'])->assertSessionHasErrors('return');
    }
}
