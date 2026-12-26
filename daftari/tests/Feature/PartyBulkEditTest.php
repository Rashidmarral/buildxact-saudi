<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartyBulkEditTest extends TestCase
{
    use RefreshDatabase;

    private function owner(string $slug = 'co-a'): User
    {
        $company = Company::create(['name' => $slug, 'slug' => $slug.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_client_bulk_edit_previews_then_applies_only_filled_fields(): void
    {
        $owner = $this->owner();
        $a = Client::create(['company_id' => $owner->company_id, 'name' => 'A', 'payment_terms_days' => 30, 'credit_limit' => 1000]);
        $b = Client::create(['company_id' => $owner->company_id, 'name' => 'B', 'payment_terms_days' => 60, 'credit_limit' => 2000]);

        $this->actingAs($owner)->post(route('app.clients.bulk-edit'), ['ids' => [$a->id, $b->id]])->assertOk()->assertSee('Preview changes');

        $this->actingAs($owner)->post(route('app.clients.bulk-edit'), ['stage' => 'preview', 'ids' => [$a->id, $b->id], 'payment_terms_days' => 45])
            ->assertOk()->assertSee('30')->assertSee('45');
        $this->assertSame(30, (int) $a->fresh()->payment_terms_days, 'Preview must not save');

        $this->actingAs($owner)->post(route('app.clients.bulk-edit'), ['stage' => 'apply', 'ids' => [$a->id, $b->id], 'payment_terms_days' => 45])
            ->assertRedirect(route('app.clients.index'));

        $this->assertSame(45, (int) $a->fresh()->payment_terms_days);
        $this->assertSame(45, (int) $b->fresh()->payment_terms_days);
        $this->assertEquals(1000, (float) $a->fresh()->credit_limit);
        $this->assertEquals(2000, (float) $b->fresh()->credit_limit);
    }

    public function test_supplier_bulk_edit_and_empty_rule_rejected(): void
    {
        $owner = $this->owner();
        $s = Supplier::create(['company_id' => $owner->company_id, 'name' => 'S', 'payment_terms_days' => 10, 'credit_limit' => 500]);

        $this->actingAs($owner)->post(route('app.suppliers.bulk-edit'), ['stage' => 'preview', 'ids' => [$s->id]])
            ->assertSessionHasErrors('payment_terms_days');

        $this->actingAs($owner)->post(route('app.suppliers.bulk-edit'), ['stage' => 'apply', 'ids' => [$s->id], 'credit_limit' => 9000])
            ->assertRedirect(route('app.suppliers.index'));

        $this->assertEquals(9000, (float) $s->fresh()->credit_limit);
        $this->assertSame(10, (int) $s->fresh()->payment_terms_days);
    }

    public function test_other_companies_records_are_untouched_and_list_shows_toolbar(): void
    {
        $owner = $this->owner('co-a');
        $other = $this->owner('co-b');
        $foreign = Client::create(['company_id' => $other->company_id, 'name' => 'F', 'payment_terms_days' => 30]);
        $mine = Client::create(['company_id' => $owner->company_id, 'name' => 'M', 'payment_terms_days' => 30]);

        $this->actingAs($owner)->post(route('app.clients.bulk-edit'), ['stage' => 'apply', 'ids' => [$foreign->id, $mine->id], 'payment_terms_days' => 90]);

        $this->assertSame(30, (int) $foreign->fresh()->payment_terms_days);
        $this->assertSame(90, (int) $mine->fresh()->payment_terms_days);

        Supplier::create(['company_id' => $owner->company_id, 'name' => 'S1']);
        $this->actingAs($owner)->get(route('app.suppliers.index'))->assertOk()->assertSee('bulk-suppliers')->assertSee('Bulk edit');
    }
}
