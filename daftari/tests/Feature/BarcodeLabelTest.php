<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Item;
use App\Models\User;
use App\Support\Code128Svg;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BarcodeLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_code128_encodes_known_value_with_valid_checksum(): void
    {
        // Reference: "ABC123" in Code 128B = start B (104) + values, checksum mod 103, stop.
        $m = Code128Svg::modules('ABC123');
        $this->assertSame('11010010000', substr($m, 0, 11)); // Start B
        $this->assertStringEndsWith('1100011101011', $m);     // Stop + termination bar
        $this->assertSame(11 * (1 + 6 + 1) + 13, strlen($m)); // start + 6 chars + checksum, then stop
        $this->assertFalse(Code128Svg::canEncode('سلام'));
        $this->assertTrue(Code128Svg::canEncode('SKU-0042 x'));
    }

    public function test_labels_page_prints_copies_and_skips_unprintable_items(): void
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $a = Item::create(['company_id' => $company->id, 'name' => 'Widget A', 'unit_price' => 10, 'type' => 'product', 'barcode' => '6281000012345']);
        $b = Item::create(['company_id' => $company->id, 'name' => 'Widget B', 'unit_price' => 10, 'type' => 'product', 'sku' => 'SKU-B']);
        $c = Item::create(['company_id' => $company->id, 'name' => 'No code', 'unit_price' => 10, 'type' => 'product']);

        $r = $this->actingAs($owner)->post(route('app.items.labels'), ['ids' => [$a->id, $b->id, $c->id], 'copies' => 2, 'columns' => 3, 'show_price' => 1, 'show_name' => 1])->assertOk();
        $r->assertSee('6281000012345', false)->assertSee('SKU-B', false);
        $this->assertSame(4, substr_count($r->getContent(), 'class="label-cell"'));
        $r->assertSee('Skipped', false)->assertSee('No code', false);
    }

    public function test_other_companys_items_are_not_printable(): void
    {
        $mine = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $mine->id, 'status' => 'active']);
        $theirs = Item::create(['company_id' => $other->id, 'name' => 'Secret', 'unit_price' => 1, 'type' => 'product', 'barcode' => '999']);

        $r = $this->actingAs($owner)->post(route('app.items.labels'), ['ids' => [$theirs->id]]);
        $this->assertStringNotContainsString('Secret', $r->getContent());
    }
}
