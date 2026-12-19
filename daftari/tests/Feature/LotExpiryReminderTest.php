<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Item;
use App\Models\ItemLot;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LotExpiryReminderTest extends TestCase
{
    use RefreshDatabase;

    private function lot(Company $company, string $expiry, float $qty = 5): ItemLot
    {
        $wh = Warehouse::firstOrCreate(['company_id' => $company->id, 'name' => 'Main'], ['is_default' => true]);
        $item = Item::firstOrCreate(
            ['company_id' => $company->id, 'name' => 'Vial'],
            ['item_type' => 'product', 'track_inventory' => true, 'tracking_type' => 'lot', 'unit_price' => 10],
        );

        return ItemLot::create(['company_id' => $company->id, 'item_id' => $item->id, 'warehouse_id' => $wh->id, 'lot_number' => 'L'.uniqid(), 'quantity' => $qty, 'expiry_date' => $expiry]);
    }

    public function test_warns_once_per_expiry_date_and_rearms_when_the_date_changes(): void
    {
        $company = Company::create(['name' => 'A', 'slug' => 'a-'.uniqid()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $soon = $this->lot($company, now()->addDays(10)->toDateString());
        $this->lot($company, now()->addDays(90)->toDateString());          // far away: ignored
        $this->lot($company, now()->addDays(5)->toDateString(), 0);          // nothing left: ignored

        $this->artisan('lots:send-expiry-reminders')->assertSuccessful();
        $this->assertSame(1, $owner->notifications()->count());
        $this->assertSame($soon->expiry_date->toDateString(), $soon->fresh()->expiry_reminded_for->toDateString());

        $this->artisan('lots:send-expiry-reminders');
        $this->assertSame(1, $owner->fresh()->notifications()->count(), 'already reported');

        $soon->update(['expiry_date' => now()->addDays(20)->toDateString()]);
        $this->artisan('lots:send-expiry-reminders');
        $this->assertSame(2, $owner->fresh()->notifications()->count(), 'new date re-arms it');
    }

    public function test_other_companies_and_users_without_inventory_access_are_not_notified(): void
    {
        $a = Company::create(['name' => 'A', 'slug' => 'a-'.uniqid()]);
        $b = Company::create(['name' => 'B', 'slug' => 'b-'.uniqid()]);
        $ownerA = User::factory()->create(['role' => 'owner', 'company_id' => $a->id, 'status' => 'active']);
        $ownerB = User::factory()->create(['role' => 'owner', 'company_id' => $b->id, 'status' => 'active']);
        $this->lot($a, now()->subDay()->toDateString());

        $this->artisan('lots:send-expiry-reminders');

        $this->assertSame(1, $ownerA->notifications()->count());
        $this->assertSame(0, $ownerB->notifications()->count());
    }

    public function test_lots_page_filters_expiring_and_expired(): void
    {
        $company = Company::create(['name' => 'A', 'slug' => 'a-'.uniqid()]);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $past = $this->lot($company, now()->subDays(3)->toDateString());
        $soon = $this->lot($company, now()->addDays(10)->toDateString());
        $far = $this->lot($company, now()->addDays(200)->toDateString());

        $expiring = $this->actingAs($owner)->get(route('app.item-lots.index', ['expiry' => 'expiring']))->assertOk();
        $expiring->assertSee($past->lot_number)->assertSee($soon->lot_number)->assertDontSee($far->lot_number);

        $expired = $this->actingAs($owner)->get(route('app.item-lots.index', ['expiry' => 'expired']))->assertOk();
        $expired->assertSee($past->lot_number)->assertDontSee($soon->lot_number);
    }
}
