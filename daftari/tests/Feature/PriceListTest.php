<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Item;
use App\Models\PriceList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PriceListTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'PL Co.', 'slug' => 'pl-'.uniqid(), 'status' => 'active', 'currency' => 'SAR', 'price_lists_enabled' => true]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $a = Item::create(['company_id' => $company->id, 'name' => 'Widget', 'unit_price' => 100, 'vat_rate' => 15, 'is_active' => true, 'type' => 'product']);
        $b = Item::create(['company_id' => $company->id, 'name' => 'Gadget', 'unit_price' => 50, 'vat_rate' => 15, 'is_active' => true, 'type' => 'product']);

        return [$company, $owner, $a, $b];
    }

    public function test_create_price_list_set_and_clear_prices(): void
    {
        [$company, $owner, $a, $b] = $this->setUpAll();

        $this->actingAs($owner)->post(route('app.price-lists.store'), ['name' => 'Wholesale'])->assertRedirect();
        $list = PriceList::firstOrFail();

        $this->put(route('app.price-lists.update', $list), ['name' => 'Wholesale', 'is_active' => '1', 'prices' => [$a->id => '80', $b->id => '']])->assertSessionHasNoErrors();
        $this->assertSame(1, $list->prices()->count());
        $this->assertSame('80.00', (string) $list->prices()->first()->price);

        $this->get(route('app.price-lists.edit', $list))->assertOk()->assertSee('Widget');

        $this->put(route('app.price-lists.update', $list), ['name' => 'Wholesale', 'is_active' => '1', 'prices' => [$a->id => '']]);
        $this->assertSame(0, $list->prices()->count());
    }

    public function test_client_price_map_and_forms_expose_the_assigned_list(): void
    {
        [$company, $owner, $a, $b] = $this->setUpAll();
        $list = PriceList::create(['company_id' => $company->id, 'name' => 'VIP']);
        $list->prices()->create(['item_id' => $a->id, 'price' => 70]);
        $vip = Client::create(['company_id' => $company->id, 'name' => 'VIP Co', 'price_list_id' => $list->id]);
        Client::create(['company_id' => $company->id, 'name' => 'Walk-in']);

        $this->actingAs($owner);
        $map = PriceList::clientPriceMap();
        $this->assertSame([$vip->id => [$a->id => 70.0]], $map);

        $this->get(route('app.invoices.create'))->assertOk()->assertSee('window.PRICE_MAP', false)->assertSee('"'.$a->id.'":70', false);
        $this->get(route('app.quotations.create'))->assertOk()->assertSee('window.PRICE_MAP', false);
    }

    public function test_inactive_lists_are_ignored_and_assignment_is_company_scoped(): void
    {
        [$company, $owner, $a] = $this->setUpAll();
        $list = PriceList::create(['company_id' => $company->id, 'name' => 'Old', 'is_active' => false]);
        $list->prices()->create(['item_id' => $a->id, 'price' => 1]);
        Client::create(['company_id' => $company->id, 'name' => 'C', 'price_list_id' => $list->id]);
        $this->actingAs($owner);
        $this->assertSame([], PriceList::clientPriceMap());

        $other = Company::create(['name' => 'Other', 'slug' => 'o-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = PriceList::create(['company_id' => $other->id, 'name' => 'Foreign']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'Mine']);
        $this->put(route('app.clients.update', $client), ['client_code' => $client->client_code, 'type' => 'company', 'name' => 'Mine', 'price_list_id' => $foreign->id])->assertSessionHasErrors('price_list_id');
    }

    public function test_deleting_a_list_returns_clients_to_standard_prices(): void
    {
        [$company, $owner] = $this->setUpAll();
        $list = PriceList::create(['company_id' => $company->id, 'name' => 'Temp']);
        $client = Client::create(['company_id' => $company->id, 'name' => 'C', 'price_list_id' => $list->id]);

        $this->actingAs($owner)->delete(route('app.price-lists.destroy', $list))->assertRedirect(route('app.price-lists.index'));
        $this->assertNull($client->fresh()->price_list_id);
    }

    public function test_feature_is_off_by_default_and_nothing_applies(): void
    {
        [$company, $owner, $a] = $this->setUpAll();
        $company->update(['price_lists_enabled' => false]);
        $list = PriceList::create(['company_id' => $company->id, 'name' => 'VIP']);
        $list->prices()->create(['item_id' => $a->id, 'price' => 70]);
        Client::create(['company_id' => $company->id, 'name' => 'VIP Co', 'price_list_id' => $list->id]);

        $this->actingAs($owner->fresh());
        $this->assertSame([], PriceList::clientPriceMap());
        $this->get(route('app.price-lists.index'))->assertRedirect(route('app.settings.index'));
        $this->post(route('app.price-lists.store'), ['name' => 'X'])->assertRedirect(route('app.settings.index'));
        $this->assertSame(1, PriceList::count());
        $this->get(route('app.clients.create'))->assertOk()->assertDontSee('price_list_id', false);
        $this->get(route('app.invoices.create'))->assertOk()->assertSee('window.PRICE_MAP = []', false);
    }

    public function test_company_can_switch_it_on_from_settings(): void
    {
        [$company, $owner] = $this->setUpAll();
        $company->update(['price_lists_enabled' => false]);

        $this->actingAs($owner->fresh())->get(route('app.settings.index'))->assertOk()->assertSee('price_lists_enabled', false);
        $this->get(route('app.price-lists.index'))->assertRedirect();

        $this->put(route('app.settings.update'), ['name' => $company->name, 'invoice_prefix' => 'INV', 'primary_customer_type' => 'b2b', 'negative_number_format' => 'minus', 'rounding_mode' => 'half_up', 'price_lists_enabled' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($company->fresh()->price_lists_enabled);
        $this->get(route('app.price-lists.index'))->assertOk();
    }
}
