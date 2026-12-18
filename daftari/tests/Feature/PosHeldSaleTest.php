<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Item;
use App\Models\PosHeldSale;
use App\Models\PosRegister;
use App\Models\PosSale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PosHeldSaleTest extends TestCase
{
    use RefreshDatabase;

    private function world(): array
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $register = PosRegister::create(['company_id' => $company->id, 'name' => 'Till 1', 'is_active' => true]);
        $item = Item::forceCreate(['company_id' => $company->id, 'name' => 'Tape', 'unit_price' => 10, 'is_active' => true]);

        return [$company, $owner, $register, $item];
    }

    private function payload(PosRegister $register, Item $item): array
    {
        return ['register_id' => $register->id, 'lines' => [['item_id' => $item->id, 'name' => 'Tape', 'quantity' => 2, 'unit_price' => 10, 'vat_rate' => 15]]];
    }

    public function test_a_cart_can_be_held_resumed_once_and_posts_nothing(): void
    {
        [$company, $owner, $register, $item] = $this->world();

        $res = $this->actingAs($owner)->postJson(route('app.pos.hold'), $this->payload($register, $item))->assertOk();
        $this->assertEqualsWithDelta(23.0, $res->json('total'), 0.001);
        $this->assertSame(1, PosHeldSale::count());
        $this->assertSame(0, PosSale::count());

        $held = PosHeldSale::firstOrFail();
        $this->actingAs($owner)->postJson(route('app.pos.held.resume', $held))->assertOk()->assertJsonPath('lines.0.item_id', $item->id);
        $this->assertSame(0, PosHeldSale::count());
        $this->actingAs($owner)->postJson(route('app.pos.held.resume', $held->id))->assertNotFound();
    }

    public function test_discard_and_company_isolation(): void
    {
        [$company, $owner, $register, $item] = $this->world();
        $this->actingAs($owner)->postJson(route('app.pos.hold'), $this->payload($register, $item));
        $held = PosHeldSale::firstOrFail();

        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $stranger = User::factory()->create(['role' => 'owner', 'company_id' => $other->id, 'status' => 'active']);
        $this->actingAs($stranger)->postJson(route('app.pos.held.resume', $held->id))->assertNotFound();
        $this->actingAs($stranger)->deleteJson(route('app.pos.held.discard', $held->id))->assertNotFound();
        $this->assertSame(1, PosHeldSale::withoutGlobalScopes()->count());

        $this->actingAs($owner)->deleteJson(route('app.pos.held.discard', $held))->assertOk();
        $this->assertSame(0, PosHeldSale::count());
    }

    public function test_cannot_hold_with_a_foreign_item_or_register(): void
    {
        [$company, $owner, $register, $item] = $this->world();
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = Item::forceCreate(['company_id' => $other->id, 'name' => 'X', 'unit_price' => 1, 'is_active' => true]);

        $this->actingAs($owner)->postJson(route('app.pos.hold'), ['register_id' => $register->id, 'lines' => [['item_id' => $foreign->id, 'quantity' => 1]]])->assertStatus(422);
        $this->assertSame(0, PosHeldSale::count());
    }
}
