<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Item;
use App\Models\PriceList;
use App\Models\PriceListBreak;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PriceListBreaksTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(bool $enabled = true): array
    {
        $company = Company::create(['name' => 'PL Co.', 'slug' => 'pl-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'price_lists_enabled' => $enabled]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $item = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'unit_price' => 50, 'vat_rate' => 15, 'is_active' => true, 'type' => 'product']);
        $list = PriceList::create(['company_id' => $company->id, 'name' => 'Wholesale', 'is_active' => true]);

        return [$company, $owner, $item, $list];
    }

    public function test_parse_accepts_good_text_and_rejects_bad(): void
    {
        $this->assertSame([[10.0, 45.0], [100.0, 42.0]], PriceListBreak::parse('100:42, 10:45'));
        $this->assertSame([], PriceListBreak::parse('  '));
        $this->assertNull(PriceListBreak::parse('10:45, 10:44'), 'same quantity twice');
        $this->assertNull(PriceListBreak::parse('ten:45'));
        $this->assertNull(PriceListBreak::parse('0:45'));
        $this->assertNull(PriceListBreak::parse(implode(',', array_map(fn ($i) => ($i + 1).':1', range(1, 11)))), 'more than 10 tiers');
    }

    public function test_breaks_are_saved_replaced_and_shown_on_the_edit_page(): void
    {
        [, $owner, $item, $list] = $this->setUpAll();
        $this->actingAs($owner);

        $this->put(route('app.price-lists.update', $list), ['name' => 'Wholesale', 'is_active' => '1', 'breaks' => [$item->id => '10:45, 100:42']])->assertSessionHasNoErrors();
        $this->assertSame(2, $list->breaks()->count());
        $this->get(route('app.price-lists.edit', $list))->assertOk()->assertSee('10:45, 100:42', false);

        $this->put(route('app.price-lists.update', $list), ['name' => 'Wholesale', 'is_active' => '1', 'breaks' => [$item->id => '5:48']]);
        $this->assertSame(1, $list->breaks()->count());
        $this->assertSame('48.00', (string) $list->breaks()->first()->price);

        $this->put(route('app.price-lists.update', $list), ['name' => 'Wholesale', 'is_active' => '1', 'breaks' => [$item->id => '']]);
        $this->assertSame(0, $list->breaks()->count());
    }

    public function test_malformed_breaks_are_refused_and_nothing_changes(): void
    {
        [, $owner, $item, $list] = $this->setUpAll();
        $this->actingAs($owner);
        $list->breaks()->create(['item_id' => $item->id, 'min_quantity' => 10, 'price' => 45]);

        $this->put(route('app.price-lists.update', $list), ['name' => 'Renamed', 'is_active' => '1', 'breaks' => [$item->id => '10-45']])->assertSessionHasErrors('breaks');
        $this->assertSame(1, $list->breaks()->count());
        $this->assertSame('Wholesale', $list->fresh()->name);
    }

    public function test_break_map_and_forms_carry_the_tiers_only_when_enabled(): void
    {
        [$company, $owner, $item, $list] = $this->setUpAll();
        $list->breaks()->create(['item_id' => $item->id, 'min_quantity' => 100, 'price' => 42]);
        $list->breaks()->create(['item_id' => $item->id, 'min_quantity' => 10, 'price' => 45]);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Big Buyer', 'price_list_id' => $list->id]);

        $this->actingAs($owner);
        $this->assertSame([$client->id => [$item->id => [[10.0, 45.0], [100.0, 42.0]]]], PriceList::clientBreakMap());
        $this->get(route('app.invoices.create'))->assertOk()->assertSee('window.BREAK_MAP', false)->assertSee('applyBreakPrice', false);
        $this->get(route('app.quotations.create'))->assertOk()->assertSee('window.BREAK_MAP', false);

        $company->update(['price_lists_enabled' => false]);
        $this->actingAs($owner->fresh());
        $this->assertSame([], PriceList::clientBreakMap());
    }
}
