<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TagsTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_tags_are_created_on_first_use_deduped_and_shown_on_the_record(): void
    {
        $owner = $this->owner();
        $client = Client::create(['company_id' => $owner->company_id, 'name' => 'Acme']);

        $this->actingAs($owner)->post(route('app.tags.sync', ['client', $client->id]), ['tags' => 'VIP, riyadh, vip , ,Riyadh'])->assertSessionDoesntHaveErrors();

        $names = Tag::forRecord($client)->pluck('name')->all();
        $this->assertSame(['riyadh', 'VIP'], $names);
        $this->actingAs($owner)->get(route('app.clients.edit', $client))->assertOk()->assertSee('VIP');
    }

    public function test_the_list_can_be_filtered_by_tag(): void
    {
        $owner = $this->owner();
        $a = Client::create(['company_id' => $owner->company_id, 'name' => 'Alpha Trading']);
        Client::create(['company_id' => $owner->company_id, 'name' => 'Beta Trading']);
        $this->actingAs($owner)->post(route('app.tags.sync', ['client', $a->id]), ['tags' => 'VIP']);
        $tag = Tag::where('name', 'VIP')->first();

        $this->actingAs($owner)->get(route('app.clients.index', ['tag' => $tag->id]))
            ->assertSee('Alpha Trading')->assertDontSee('Beta Trading');
        $this->actingAs($owner)->get(route('app.clients.index'))->assertSee('Beta Trading');
    }

    public function test_removing_every_tag_clears_the_record_and_deleting_a_tag_removes_it_everywhere(): void
    {
        $owner = $this->owner();
        $c = Client::create(['company_id' => $owner->company_id, 'name' => 'Acme']);
        $this->actingAs($owner)->post(route('app.tags.sync', ['client', $c->id]), ['tags' => 'A,B']);
        $this->actingAs($owner)->post(route('app.tags.sync', ['client', $c->id]), ['tags' => 'A']);
        $this->assertSame(['A'], Tag::forRecord($c)->pluck('name')->all());

        $this->actingAs($owner)->delete(route('app.tags.destroy', Tag::where('name', 'A')->first()));
        $this->assertCount(0, Tag::forRecord($c));
        $this->actingAs($owner)->get(route('app.tags.index'))->assertOk();
    }

    public function test_tags_never_leak_between_companies_and_unknown_types_404(): void
    {
        $a = $this->owner();
        $b = $this->owner();
        $c = Client::create(['company_id' => $a->company_id, 'name' => 'Acme']);
        $this->actingAs($a)->post(route('app.tags.sync', ['client', $c->id]), ['tags' => 'Secret']);

        $this->actingAs($b)->post(route('app.tags.sync', ['client', $c->id]), ['tags' => 'X'])->assertNotFound();
        $this->actingAs($b)->get(route('app.tags.index'))->assertDontSee('Secret');
        $this->actingAs($a)->post(route('app.tags.sync', ['user', 1]), ['tags' => 'X'])->assertNotFound();
    }
}
