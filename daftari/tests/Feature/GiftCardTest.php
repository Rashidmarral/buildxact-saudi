<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\GiftCard;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\PosRegister;
use App\Models\PosSale;
use App\Models\User;
use App\Services\Accounting\LedgerPostingService;
use App\Services\Pos\GiftCardService;
use App\Services\Pos\PosSaleService;
use App\Services\Pos\PosShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GiftCardTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $c = Company::create(['name' => 'Gift Co', 'slug' => 'gc-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);
        $this->actingAs($u);
        $bank = BankAccount::create(['company_id' => $c->id, 'name' => 'Main', 'type' => 'bank', 'opening_balance' => 0, 'is_active' => true]);
        $item = Item::create(['company_id' => $c->id, 'name' => 'Widget', 'sku' => 'W1', 'unit_price' => 100, 'purchase_price' => 60, 'vat_rate' => 15, 'track_inventory' => false, 'is_active' => true]);
        $reg = PosRegister::create(['company_id' => $c->id, 'name' => 'Till 1']);
        $shift = app(PosShiftService::class)->open($reg, 0);

        return [$c, $bank, $item, $shift];
    }

    private function sell(float $amount = 200, array $extra = [])
    {
        [, $bank] = [null, BankAccount::first()];

        return $this->post(route('app.gift-cards.store'), $extra + ['amount' => $amount, 'bank_account_id' => $bank->id]);
    }

    private function pay($shift, $item, array $payments)
    {
        return app(PosSaleService::class)->checkout($shift, [['item_id' => $item->id, 'quantity' => 1]], $payments, null, app(LedgerPostingService::class));
    }

    public function test_selling_a_card_books_a_liability_not_revenue(): void
    {
        [$c, $bank] = $this->setUpAll();

        $this->sell(200)->assertSessionDoesntHaveErrors();
        $card = GiftCard::firstOrFail();

        $this->assertEqualsWithDelta(200, (float) $card->balance, 0.001);
        $this->assertEqualsWithDelta(200, $bank->fresh()->currentBalance(), 0.005);
        $entry = JournalEntry::where('source_type', 'gift_card')->with('lines')->firstOrFail();
        $liability = app(GiftCardService::class)->liabilityAccount($c);
        $this->assertEqualsWithDelta(200, (float) $entry->lines->firstWhere('account_id', $liability->id)->credit, 0.005);
        $this->assertSame(0, JournalEntry::where('source_type', 'pos_sale')->count());
    }

    public function test_a_card_pays_for_a_sale_and_vat_and_revenue_are_recognised_then(): void
    {
        [$c, $bank, $item, $shift] = $this->setUpAll();
        $this->sell(200, ['code' => 'gift-1']);

        $sale = $this->pay($shift, $item, [['method' => 'gift_card', 'amount' => 115, 'reference' => 'GIFT-1']]);

        $this->assertEqualsWithDelta(85, (float) GiftCard::first()->balance, 0.001);
        $entry = JournalEntry::where('source_type', 'pos_sale')->with('lines')->firstOrFail();
        $liability = app(GiftCardService::class)->liabilityAccount($c);
        $this->assertEqualsWithDelta(115, (float) $entry->lines->firstWhere('account_id', $liability->id)->debit, 0.005);
        $this->assertEqualsWithDelta(0, (float) $entry->lines->sum('debit') - (float) $entry->lines->sum('credit'), 0.01);
        $this->assertSame(1, $sale->payments->count());
    }

    public function test_a_card_can_be_combined_with_cash_and_a_used_up_card_is_marked_used(): void
    {
        [$c, , $item, $shift] = $this->setUpAll();
        $this->sell(50, ['code' => 'half']);

        $this->pay($shift, $item, [['method' => 'gift_card', 'amount' => 50, 'reference' => 'HALF'], ['method' => 'cash', 'amount' => 65]]);

        $card = GiftCard::firstOrFail();
        $this->assertEqualsWithDelta(0, (float) $card->balance, 0.001);
        $this->assertSame('used', $card->status);
    }

    public function test_it_refuses_unknown_cards_overspending_and_expired_cards_and_nothing_is_saved(): void
    {
        [$c, , $item, $shift] = $this->setUpAll();
        $this->sell(50, ['code' => 'small']);
        $expired = GiftCard::create(['company_id' => $c->id, 'code' => 'OLD', 'initial_amount' => 500, 'balance' => 500, 'status' => 'active', 'expires_at' => now()->subDay()]);

        foreach ([['NOPE', 115], ['SMALL', 115], ['OLD', 115]] as [$code, $amt]) {
            try {
                $this->pay($shift, $item, [['method' => 'gift_card', 'amount' => $amt, 'reference' => $code]]);
                $this->fail('Expected a refusal for '.$code);
            } catch (\RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->assertSame(0, PosSale::count());
        $this->assertEqualsWithDelta(50, (float) GiftCard::where('code', 'SMALL')->value('balance'), 0.001);
        $this->assertEqualsWithDelta(500, (float) $expired->fresh()->balance, 0.001);
    }

    public function test_voiding_the_sale_gives_the_value_back(): void
    {
        [, , $item, $shift] = $this->setUpAll();
        $this->sell(200, ['code' => 'back']);
        $sale = $this->pay($shift, $item, [['method' => 'gift_card', 'amount' => 115, 'reference' => 'BACK']]);

        app(PosSaleService::class)->void($sale, 'Mistake', app(LedgerPostingService::class));

        $card = GiftCard::firstOrFail();
        $this->assertEqualsWithDelta(200, (float) $card->balance, 0.001);
        $this->assertSame('active', $card->status);
    }

    public function test_an_unused_card_can_be_cancelled_but_a_used_one_cannot(): void
    {
        [, , $item, $shift] = $this->setUpAll();
        $this->sell(100, ['code' => 'a']);
        $this->sell(100, ['code' => 'b']);
        $this->pay($shift, $item, [['method' => 'gift_card', 'amount' => 100, 'reference' => 'B'], ['method' => 'cash', 'amount' => 15]]);

        $a = GiftCard::where('code', 'A')->firstOrFail();
        $b = GiftCard::where('code', 'B')->firstOrFail();

        $this->post(route('app.gift-cards.void', $b))->assertSessionHasErrors('gift_card');
        $this->post(route('app.gift-cards.void', $a))->assertSessionDoesntHaveErrors();
        $this->assertSame('void', $a->fresh()->status);
    }

    public function test_the_pages_render_and_the_terminal_offers_the_gift_card_tender(): void
    {
        $this->setUpAll();
        $this->sell(75)->assertSessionDoesntHaveErrors();
        $card = GiftCard::firstOrFail();

        $this->get(route('app.gift-cards.index'))->assertOk()->assertSee($card->code);
        $this->get(route('app.gift-cards.show', $card))->assertOk()->assertSee('Not used yet.');
        $this->get(route('app.pos.terminal'))->assertOk()->assertSee('gift_card', false);
    }

    public function test_a_duplicate_code_is_refused(): void
    {
        $this->setUpAll();
        $this->sell(10, ['code' => 'dup'])->assertSessionDoesntHaveErrors();

        $this->sell(10, ['code' => 'DUP'])->assertSessionHasErrors('gift_card');
        $this->assertSame(1, GiftCard::count());
    }
}
