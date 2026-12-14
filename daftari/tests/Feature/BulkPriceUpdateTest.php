<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkPriceUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'P Co.', 'slug' => 'p-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $a = Item::create(['company_id' => $company->id, 'name' => 'A', 'unit_price' => 100, 'purchase_price' => 60, 'type' => 'product']);
        $b = Item::create(['company_id' => $company->id, 'name' => 'B', 'unit_price' => 33.33, 'purchase_price' => null, 'type' => 'product']);

        return [$owner, $a, $b];
    }

    private function rule(array $extra = []): array
    {
        return $extra + ['field' => 'unit_price', 'mode' => 'increase_percent', 'value' => 10, 'rounding' => 'none'];
    }

    public function test_preview_saves_nothing_and_apply_updates_prices(): void
    {
        [$owner, $a, $b] = $this->setUpAll();
        $ids = [$a->id, $b->id];

        $this->actingAs($owner)->post(route('app.items.bulk-price'), ['ids' => $ids, 'stage' => 'form'])->assertOk();
        $this->post(route('app.items.bulk-price'), ['ids' => $ids, 'stage' => 'preview'] + $this->rule())->assertOk()->assertSee('110.00');
        $this->assertEquals(100, $a->fresh()->unit_price);

        $this->post(route('app.items.bulk-price'), ['ids' => $ids, 'stage' => 'apply'] + $this->rule())->assertRedirect(route('app.items.index'));
        $this->assertEquals(110.00, (float) $a->fresh()->unit_price);
        $this->assertEquals(36.66, (float) $b->fresh()->unit_price);
    }

    public function test_rounding_decrease_set_to_and_missing_prices(): void
    {
        [$owner, $a, $b] = $this->setUpAll();
        $ids = [$a->id, $b->id];

        $this->actingAs($owner)->post(route('app.items.bulk-price'), ['ids' => $ids, 'stage' => 'apply'] + $this->rule(['mode' => 'decrease_percent', 'value' => 15, 'rounding' => 'whole', 'field' => 'purchase_price']));
        $this->assertEquals(51.0, (float) $a->fresh()->purchase_price); // 60 * 0.85
        $this->assertNull($b->fresh()->purchase_price); // no price: skipped

        $this->post(route('app.items.bulk-price'), ['ids' => $ids, 'stage' => 'apply'] + $this->rule(['mode' => 'set_to', 'value' => 20, 'field' => 'purchase_price']));
        $this->assertEquals(20.0, (float) $b->fresh()->purchase_price);
    }

    public function test_never_goes_negative_and_rejects_bad_input(): void
    {
        [$owner, $a] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.items.bulk-price'), ['ids' => [$a->id], 'stage' => 'apply'] + $this->rule(['mode' => 'subtract_amount', 'value' => 500]));
        $this->assertEquals(0.0, (float) $a->fresh()->unit_price);

        $this->post(route('app.items.bulk-price'), ['ids' => [$a->id], 'stage' => 'preview'] + $this->rule(['mode' => 'decrease_percent', 'value' => 150]))->assertSessionHasErrors('value');
        $this->post(route('app.items.bulk-price'), ['ids' => [$a->id], 'stage' => 'apply'] + $this->rule(['field' => 'name']))->assertSessionHasErrors('field');
    }

    public function test_cannot_touch_another_companys_items(): void
    {
        [$owner, $a] = $this->setUpAll();
        [$other, $otherItem] = $this->setUpAll();
        $this->actingAs($owner)->post(route('app.items.bulk-price'), ['ids' => [$otherItem->id], 'stage' => 'apply'] + $this->rule());
        $this->assertEquals(100, $otherItem->fresh()->unit_price);
    }
}
