<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\SavedView;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SavedViewTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        $company = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);

        return User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
    }

    public function test_saves_current_filters_and_redirects_back_to_the_filtered_list(): void
    {
        $user = $this->user();

        $this->actingAs($user)->post(route('app.saved-views.store'), [
            'route_name' => 'app.invoices.index',
            'name' => 'Overdue',
            'query' => ['status' => 'overdue', 'page' => '3', 'q' => ''],
        ])->assertRedirect(route('app.invoices.index', ['status' => 'overdue']));

        $view = SavedView::first();
        $this->assertSame(['status' => 'overdue'], $view->query);
        $this->assertSame($user->id, $view->user_id);
    }

    public function test_view_appears_on_the_list_page_and_is_highlighted_when_active(): void
    {
        $user = $this->user();
        SavedView::create(['company_id' => $user->company_id, 'user_id' => $user->id, 'route_name' => 'app.invoices.index', 'name' => 'Overdue ones', 'query' => ['status' => 'overdue']]);

        $this->actingAs($user)->get(route('app.invoices.index'))->assertOk()->assertSee('Overdue ones');
        $this->actingAs($user)->get(route('app.bills.index'))->assertOk()->assertDontSee('Overdue ones');
        $this->actingAs($user)->get(route('app.invoices.index', ['status' => 'unpaid']))->assertOk()->assertSee('Save current filters');
    }

    public function test_cannot_save_without_filters_or_on_a_non_list_route(): void
    {
        $user = $this->user();

        $this->actingAs($user)->post(route('app.saved-views.store'), ['route_name' => 'app.invoices.index', 'name' => 'Empty', 'query' => ['page' => '2']])
            ->assertSessionHasErrors('name');
        $this->actingAs($user)->post(route('app.saved-views.store'), ['route_name' => 'app.invoices.store', 'name' => 'X', 'query' => ['a' => 'b']])
            ->assertSessionHasErrors('route_name');
        $this->actingAs($user)->post(route('app.saved-views.store'), ['route_name' => 'nonexistent.route', 'name' => 'X', 'query' => ['a' => 'b']])
            ->assertSessionHasErrors('route_name');
        $this->assertSame(0, SavedView::count());
    }

    public function test_same_name_updates_instead_of_duplicating(): void
    {
        $user = $this->user();
        foreach (['overdue', 'paid'] as $status) {
            $this->actingAs($user)->post(route('app.saved-views.store'), ['route_name' => 'app.invoices.index', 'name' => 'Mine', 'query' => ['status' => $status]]);
        }

        $this->assertSame(1, SavedView::count());
        $this->assertSame(['status' => 'paid'], SavedView::first()->query);
    }

    public function test_only_the_owner_can_delete_a_view_and_views_are_private(): void
    {
        $owner = $this->user();
        $other = User::factory()->create(['role' => 'owner', 'company_id' => $owner->company_id, 'status' => 'active']);
        $view = SavedView::create(['company_id' => $owner->company_id, 'user_id' => $owner->id, 'route_name' => 'app.invoices.index', 'name' => 'Private', 'query' => ['status' => 'paid']]);

        $this->actingAs($other)->get(route('app.invoices.index'))->assertDontSee('Private');
        $this->actingAs($other)->delete(route('app.saved-views.destroy', $view))->assertNotFound();
        $this->assertSame(1, SavedView::count());

        $this->actingAs($owner)->delete(route('app.saved-views.destroy', $view))->assertRedirect();
        $this->assertSame(0, SavedView::count());
    }
}
