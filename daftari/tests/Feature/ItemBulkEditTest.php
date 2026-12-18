<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItemBulkEditTest extends TestCase
{
    use RefreshDatabase;

    private function owner(string $slug): User
    {
        $company = Company::create(['name' => $slug, 'slug' => $slug.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    private function item(User $u, string $name, array $extra = []): Item
    {
        return Item::create(array_merge(['company_id' => $u->company_id, 'name' => $name, 'item_type' => 'product', 'unit_price' => 10, 'vat_rate' => 15, 'is_active' => true], $extra));
    }

    public function test_preview_does_not_save_and_apply_changes_only_filled_fields(): void
    {
        $owner = $this->owner('a');
        $a = $this->item($owner, 'Tyre', ['category' => 'Tires']);
        $b = $this->item($owner, 'Bolt', ['track_inventory' => true, 'reorder_point' => 5]);

        $this->actingAs($owner)->post(route('app.items.bulk-edit'), ['ids' => [$a->id, $b->id]])->assertOk()->assertSee('Preview changes');

        $this->actingAs($owner)->post(route('app.items.bulk-edit'), ['stage' => 'preview', 'ids' => [$a->id, $b->id], 'category' => 'Spare parts', 'reorder_point' => 20])
            ->assertOk()->assertSee('Spare parts')->assertSee('Does not apply');
        $this->assertSame('Tires', $a->fresh()->category);

        $this->actingAs($owner)->post(route('app.items.bulk-edit'), ['stage' => 'apply', 'ids' => [$a->id, $b->id], 'category' => 'Spare parts', 'reorder_point' => 20, 'is_active' => '0'])
            ->assertRedirect(route('app.items.index'));

        $this->assertSame('Spare parts', $a->fresh()->category);
        $this->assertEquals(15, (float) $a->fresh()->vat_rate, 'untouched field stays');
        $this->assertFalse((bool) $a->fresh()->is_active);
        $this->assertEquals(20, (float) $b->fresh()->reorder_point);
        $this->assertNull($a->fresh()->reorder_point, 'reorder point skipped for items that do not track stock');
    }

    public function test_category_takes_existing_spelling_and_other_company_is_untouched(): void
    {
        $owner = $this->owner('a');
        $other = $this->owner('b');
        $this->item($owner, 'First', ['category' => 'Spare Parts']);
        $x = $this->item($owner, 'X');
        $foreign = $this->item($other, 'F', ['category' => 'Keep']);

        $this->actingAs($owner)->post(route('app.items.bulk-edit'), ['stage' => 'apply', 'ids' => [$x->id, $foreign->id], 'category' => 'spare parts']);

        $this->assertSame('Spare Parts', $x->fresh()->category);
        $this->assertSame('Keep', $foreign->fresh()->category);
    }

    public function test_empty_rule_is_rejected_and_toolbar_shows_the_action(): void
    {
        $owner = $this->owner('a');
        $i = $this->item($owner, 'Only');

        $this->actingAs($owner)->post(route('app.items.bulk-edit'), ['stage' => 'preview', 'ids' => [$i->id]])->assertSessionHasErrors('category');
        $this->actingAs($owner)->get(route('app.items.index'))->assertOk()->assertSee(route('app.items.bulk-edit'), false);
    }
}
