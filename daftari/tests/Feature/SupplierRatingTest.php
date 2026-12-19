<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Supplier;
use App\Models\SupplierRating;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierRatingTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAll(): array
    {
        $company = Company::create(['name' => 'Rate Co.', 'slug' => 'rate-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Sup Co', 'type' => 'company']);

        return [$company, $owner, $supplier];
    }

    public function test_ratings_average_and_show_on_the_list_and_edit_page(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll();
        $this->actingAs($owner);

        $this->post(route('app.suppliers.ratings.store', $supplier), ['quality' => 5, 'delivery' => 4, 'price' => 3, 'service' => 4, 'comment' => 'Good'])->assertSessionHasNoErrors();
        $this->post(route('app.suppliers.ratings.store', $supplier), ['quality' => 3, 'delivery' => 3, 'price' => 3, 'service' => 3]);

        $this->assertSame(3.5, $supplier->fresh()->averageRating());
        $this->get(route('app.suppliers.index'))->assertOk()->assertSee('★ 3.5');
        $this->get(route('app.suppliers.edit', $supplier))->assertOk()->assertSee('Supplier rating')->assertSee('Good');
    }

    public function test_scores_must_be_1_to_5_and_unrated_shows_dash(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll();
        $this->actingAs($owner);
        $this->assertNull($supplier->averageRating());
        $this->post(route('app.suppliers.ratings.store', $supplier), ['quality' => 6, 'delivery' => 4, 'price' => 3, 'service' => 0])->assertSessionHasErrors(['quality', 'service']);
        $this->assertSame(0, SupplierRating::count());
    }

    public function test_a_rating_can_be_deleted_only_through_its_own_supplier(): void
    {
        [$company, $owner, $supplier] = $this->setUpAll();
        $other = Supplier::create(['company_id' => $company->id, 'name' => 'Other', 'type' => 'company']);
        $this->actingAs($owner);
        $this->post(route('app.suppliers.ratings.store', $supplier), ['quality' => 5, 'delivery' => 5, 'price' => 5, 'service' => 5]);
        $rating = SupplierRating::firstOrFail();

        $this->delete(route('app.suppliers.ratings.destroy', [$other, $rating]))->assertNotFound();
        $this->delete(route('app.suppliers.ratings.destroy', [$supplier, $rating]))->assertSessionHasNoErrors();
        $this->assertSame(0, SupplierRating::count());
    }
}
