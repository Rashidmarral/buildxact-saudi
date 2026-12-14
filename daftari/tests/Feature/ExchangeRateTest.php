<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Company;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExchangeRateTest extends TestCase
{
    use RefreshDatabase;

    private function boot2(): array
    {
        $c = Company::create(['name' => 'Co', 'slug' => 'co-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        Account::seedSystemAccounts($c->id);
        AccountMapping::seedDefaults($c->id);
        foreach ([['SAR', 'Riyal'], ['USD', 'Dollar'], ['EUR', 'Euro']] as $i => [$code, $name]) {
            Currency::firstOrCreate(['code' => $code], ['name' => $name, 'symbol' => $code, 'decimal_places' => 2, 'decimal_separator' => '.', 'thousands_separator' => ',', 'symbol_position' => 'before', 'is_active' => true, 'sort_order' => $i]);
        }
        $u = User::factory()->create(['role' => 'owner', 'company_id' => $c->id, 'status' => 'active']);

        return [$c, $u];
    }

    public function test_manual_rate_saved_and_latest_wins(): void
    {
        [$c, $u] = $this->boot2();
        $this->actingAs($u)->post(route('app.exchange-rates.store'), ['currency' => 'USD', 'rate' => 3.75, 'rate_date' => now()->subDays(2)->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($u)->post(route('app.exchange-rates.store'), ['currency' => 'USD', 'rate' => 3.76, 'rate_date' => now()->toDateString()])->assertSessionHasNoErrors();

        $this->assertSame(3.76, ExchangeRate::latestMap($c->id)['USD']);
        $this->actingAs($u)->get(route('app.exchange-rates.index'))->assertOk()->assertSee('3.760000');
    }

    public function test_rejects_base_currency_future_date_and_bad_rate(): void
    {
        [$c, $u] = $this->boot2();
        $this->actingAs($u)->post(route('app.exchange-rates.store'), ['currency' => 'SAR', 'rate' => 1, 'rate_date' => now()->toDateString()])->assertSessionHasErrors('currency');
        $this->actingAs($u)->post(route('app.exchange-rates.store'), ['currency' => 'USD', 'rate' => 3.75, 'rate_date' => now()->addDay()->toDateString()])->assertSessionHasErrors('rate_date');
        $this->actingAs($u)->post(route('app.exchange-rates.store'), ['currency' => 'USD', 'rate' => 0, 'rate_date' => now()->toDateString()])->assertSessionHasErrors('rate');
    }

    public function test_auto_fetch_off_by_default_and_command_skips(): void
    {
        [$c] = $this->boot2();
        Http::fake();
        $this->assertFalse((bool) $c->fresh()->auto_exchange_rates);
        $this->artisan('exchange-rates:fetch')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame(0, ExchangeRate::withoutGlobalScopes()->count());
    }

    public function test_auto_fetch_stores_inverted_rates_for_active_currencies(): void
    {
        [$c, $u] = $this->boot2();
        Http::fake(['*' => Http::response(['result' => 'success', 'rates' => ['SAR' => 1, 'USD' => 0.2666667, 'EUR' => 0.25, 'JPY' => 40]])]);
        $this->actingAs($u)->post(route('app.exchange-rates.auto'), ['auto_exchange_rates' => 1]);
        $this->assertTrue((bool) $c->fresh()->auto_exchange_rates);

        $this->artisan('exchange-rates:fetch')->assertSuccessful();

        $map = ExchangeRate::latestMap($c->id);
        $this->assertEqualsWithDelta(3.75, $map['USD'], 0.001);
        $this->assertEqualsWithDelta(4.0, $map['EUR'], 0.001);
        $this->assertArrayNotHasKey('JPY', $map);   // not an active currency
        $this->assertArrayNotHasKey('SAR', $map);   // base currency
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/SAR') && ! str_contains($r->url(), 'co-'));
    }

    public function test_fetch_failure_is_reported_not_thrown(): void
    {
        [$c, $u] = $this->boot2();
        Http::fake(['*' => Http::response('nope', 500)]);
        $this->actingAs($u)->post(route('app.exchange-rates.fetch'))->assertSessionHasErrors('fetch');
    }

    public function test_invoice_form_exposes_stored_rates(): void
    {
        [$c, $u] = $this->boot2();
        ExchangeRate::create(['company_id' => $c->id, 'currency' => 'USD', 'rate' => 3.75, 'rate_date' => now()->toDateString(), 'source' => 'manual']);
        $this->actingAs($u)->get(route('app.invoices.create'))->assertOk()->assertSee('STORED_RATES', false)->assertSee('"USD":3.75', false);
    }

    public function test_other_company_cannot_delete_rate(): void
    {
        [$c, $u] = $this->boot2();
        $other = Company::create(['name' => 'B', 'slug' => 'b-'.uniqid(), 'status' => 'active', 'currency' => 'SAR']);
        $r = ExchangeRate::create(['company_id' => $other->id, 'currency' => 'USD', 'rate' => 3.75, 'rate_date' => now()->toDateString(), 'source' => 'manual']);
        $this->actingAs($u)->delete(route('app.exchange-rates.destroy', $r))->assertNotFound();
    }
}
