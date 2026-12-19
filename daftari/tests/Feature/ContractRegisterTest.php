<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Supplier;
use App\Models\User;
use App\Notifications\GenericNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ContractRegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function world(): array
    {
        Carbon::setTestNow('2027-03-10');
        $company = Company::create(['name' => 'CT Co', 'slug' => 'ct-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $owner = User::factory()->create(['role' => 'owner', 'company_id' => $company->id, 'status' => 'active']);
        $client = Client::create(['company_id' => $company->id, 'client_code' => 'C1', 'name' => 'Big Client']);
        $supplier = Supplier::create(['company_id' => $company->id, 'supplier_code' => 'S1', 'name' => 'Cool Supplier']);
        $this->actingAs($owner);

        return [$company, $owner, $client, $supplier];
    }

    private function make(Company $c, array $o = []): Contract
    {
        return Contract::create(array_merge(['company_id' => $c->id, 'kind' => 'other', 'counterparty_name' => 'Landlord', 'title' => 'Office lease', 'start_date' => '2026-01-01', 'end_date' => '2027-12-31', 'renewal_notice_days' => 60, 'status' => 'active'], $o));
    }

    public function test_create_edit_delete_and_the_party_must_match_the_type(): void
    {
        [$company, , $client, $supplier] = $this->world();

        $base = ['title' => 'Maintenance', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'renewal_notice_days' => 30, 'status' => 'active'];

        $this->post(route('app.contracts.store'), $base + ['kind' => 'customer'])->assertSessionHasErrors('client_id');
        $this->post(route('app.contracts.store'), $base + ['kind' => 'supplier'])->assertSessionHasErrors('supplier_id');
        $this->post(route('app.contracts.store'), $base + ['kind' => 'other'])->assertSessionHasErrors('counterparty_name');
        $this->post(route('app.contracts.store'), $base + ['kind' => 'customer', 'client_id' => $client->id, 'supplier_id' => $supplier->id])->assertSessionHasNoErrors();

        $c = Contract::firstOrFail();
        $this->assertSame($client->id, $c->client_id);
        $this->assertNull($c->supplier_id);                      // the other party is dropped
        $this->assertSame('Big Client', $c->counterpartyName());

        $this->put(route('app.contracts.update', $c), array_merge($base, ['kind' => 'supplier', 'supplier_id' => $supplier->id, 'end_date' => '2026-12-31']))->assertSessionHasErrors('end_date');
        $this->put(route('app.contracts.update', $c), $base + ['kind' => 'supplier', 'supplier_id' => $supplier->id, 'auto_renews' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($c->fresh()->client_id);
        $this->assertTrue($c->fresh()->auto_renews);

        $this->get(route('app.contracts.index'))->assertOk()->assertSee('Maintenance')->assertSee('Cool Supplier');
        $this->get(route('app.contracts.create'))->assertOk();
        $this->get(route('app.contracts.edit', $c))->assertOk();

        $this->delete(route('app.contracts.destroy', $c))->assertRedirect();
        $this->assertSame(0, Contract::count());
    }

    public function test_another_companys_client_is_rejected(): void
    {
        [$company] = $this->world();
        $other = Company::create(['name' => 'Other', 'slug' => 'ot-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $foreign = Client::create(['company_id' => $other->id, 'client_code' => 'X', 'name' => 'Foreign']);

        $this->post(route('app.contracts.store'), ['kind' => 'customer', 'client_id' => $foreign->id, 'title' => 'T', 'start_date' => '2027-01-01', 'renewal_notice_days' => 30, 'status' => 'active'])
            ->assertSessionHasErrors('client_id');
        $this->assertSame(0, Contract::count());
    }

    public function test_lifecycle_and_list_filters(): void
    {
        [$company] = $this->world();                                   // today = 2027-03-10
        $this->make($company, ['title' => 'Open', 'end_date' => null]);
        $this->make($company, ['title' => 'Far', 'end_date' => '2027-12-31']);
        $this->make($company, ['title' => 'Soon', 'end_date' => '2027-04-20']);      // 41 days, notice 60
        $this->make($company, ['title' => 'Lapsed', 'end_date' => '2027-02-01']);
        $this->make($company, ['title' => 'Done', 'status' => 'ended']);

        $this->assertSame('expiring', Contract::where('title', 'Soon')->first()->lifecycle());
        $this->assertSame('expired', Contract::where('title', 'Lapsed')->first()->lifecycle());
        $this->assertSame('active', Contract::where('title', 'Open')->first()->lifecycle());

        $names = function (string $f) {
            $list = $this->get(route('app.contracts.index', ['filter' => $f]))->assertOk()->viewData('contracts');

            return collect($list instanceof \Illuminate\Contracts\Pagination\Paginator ? $list->items() : $list)->pluck('title')->sort()->values()->all();
        };
        $this->assertSame(['Done', 'Far', 'Lapsed', 'Open', 'Soon'], $names('all'));
        $this->assertSame(['Far', 'Open', 'Soon'], $names('active'));
        $this->assertSame(['Soon'], $names('expiring'));
        $this->assertSame(['Lapsed'], $names('expired'));
        $this->assertSame(['Done'], $names('ended'));
    }

    public function test_renewal_reminder_fires_once_per_end_date_and_rearms_on_renewal(): void
    {
        Notification::fake();
        [$company, $owner] = $this->world();
        $soon = $this->make($company, ['title' => 'Soon', 'end_date' => '2027-04-20']);
        $this->make($company, ['title' => 'Far', 'end_date' => '2027-12-31']);
        $this->make($company, ['title' => 'Lapsed', 'end_date' => '2027-02-01']);
        $this->make($company, ['title' => 'Done', 'end_date' => '2027-04-01', 'status' => 'ended']);
        $this->make($company, ['title' => 'Open', 'end_date' => null]);

        $this->artisan('contracts:send-renewal-reminders')->assertSuccessful();
        Notification::assertSentToTimes($owner, GenericNotification::class, 1);
        $this->assertSame('2027-04-20', $soon->fresh()->reminded_for_end_date->toDateString());

        $this->artisan('contracts:send-renewal-reminders')->assertSuccessful();
        Notification::assertSentToTimes($owner, GenericNotification::class, 1);   // not again

        // Renewing moves the end date (still inside the window here): re-armed, reminded once more.
        $this->put(route('app.contracts.update', $soon), ['kind' => 'other', 'counterparty_name' => 'Landlord', 'title' => 'Soon', 'start_date' => '2026-01-01', 'end_date' => '2027-05-01', 'renewal_notice_days' => 60, 'status' => 'active'])->assertSessionHasNoErrors();
        $this->assertNull($soon->fresh()->reminded_for_end_date);
        $this->artisan('contracts:send-renewal-reminders')->assertSuccessful();
        Notification::assertSentToTimes($owner, GenericNotification::class, 2);
    }
}
