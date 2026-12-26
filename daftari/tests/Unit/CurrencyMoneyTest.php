<?php

namespace Tests\Unit;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Setting;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CurrencyMoneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Money caches Currency lookups in a static array for the life of
        // the process — RefreshDatabase resets the DB between tests but
        // not that cache, so a code reused across tests (e.g. 'SAR')
        // would otherwise return a stale, possibly since-deleted row.
        Money::clearCache();
    }

    public function test_money_format_uses_the_currency_own_decimal_places_and_separators(): void
    {
        Currency::create([
            'code' => 'KWD', 'name' => 'Kuwaiti Dinar', 'symbol' => 'KWD',
            'decimal_places' => 3, 'decimal_separator' => '.', 'thousands_separator' => ',',
            'symbol_position' => 'before', 'is_active' => true,
        ]);

        $this->assertSame('KWD 1,234.567', Money::format(1234.567, 'KWD'));
    }

    public function test_money_format_respects_symbol_position_after(): void
    {
        Currency::create([
            'code' => 'EUR', 'name' => 'Euro', 'symbol' => '€',
            'decimal_places' => 2, 'decimal_separator' => ',', 'thousands_separator' => '.',
            'symbol_position' => 'after', 'is_active' => true,
        ]);

        $this->assertSame('1.234,50 €', Money::format(1234.5, 'EUR'));
    }

    public function test_money_format_falls_back_to_two_decimals_when_currency_is_unknown(): void
    {
        $this->assertSame('XYZ 1,234.50', Money::format(1234.5, 'XYZ'));
    }

    public function test_money_uses_the_platform_default_currency_when_none_given(): void
    {
        Currency::create([
            'code' => 'SAR', 'name' => 'Saudi Riyal', 'symbol' => 'SAR',
            'decimal_places' => 2, 'decimal_separator' => '.', 'thousands_separator' => ',',
            'symbol_position' => 'before', 'is_active' => true, 'is_default' => true,
        ]);

        Setting::set('general_default_currency', 'SAR');

        $this->assertSame('SAR 500.00', Money::format(500));
    }

    public function test_make_default_unsets_the_previous_default(): void
    {
        $sar = Currency::create(['code' => 'SAR', 'name' => 'Saudi Riyal', 'symbol' => 'SAR', 'is_default' => true, 'is_active' => true]);
        $usd = Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$']);

        $usd->makeDefault();

        $this->assertFalse($sar->fresh()->is_default);
        $this->assertTrue($usd->fresh()->is_default);
        $this->assertTrue($usd->fresh()->is_active, 'making a currency the default should also activate it');
    }

    public function test_active_scope_excludes_inactive_currencies(): void
    {
        Currency::create(['code' => 'SAR', 'name' => 'Saudi Riyal', 'symbol' => 'SAR', 'is_active' => true]);
        Currency::create(['code' => 'JOD', 'name' => 'Jordanian Dinar', 'symbol' => 'JOD', 'is_active' => false]);

        $codes = Currency::active()->pluck('code');

        $this->assertTrue($codes->contains('SAR'));
        $this->assertFalse($codes->contains('JOD'));
    }

    /**
     * Hamly ERP's own "Rounding mode" business setting, applied to this
     * app's equivalent (Money::roundForCompany(), used by every line
     * item's VAT/total calculation) — half_up/half_even only change how
     * an exact tie (…50) breaks; always_up/always_down round every
     * non-exact value up or down regardless of which way it's actually
     * closer to.
     */
    public function test_half_up_rounds_an_exact_tie_away_from_zero(): void
    {
        $this->assertSame(10.13, Money::roundWithMode(10.125, 2, 'half_up'));
        $this->assertSame(10.12, Money::roundWithMode(10.124, 2, 'half_up'));
    }

    public function test_half_even_rounds_an_exact_tie_to_the_nearest_even_digit(): void
    {
        $this->assertSame(10.12, Money::roundWithMode(10.125, 2, 'half_even'), '10.125 ties between .12 and .13 — .12 is even');
        $this->assertSame(10.14, Money::roundWithMode(10.135, 2, 'half_even'), '10.135 ties between .13 and .14 — .14 is even');
    }

    public function test_always_up_rounds_every_non_exact_value_up_regardless_of_distance(): void
    {
        $this->assertSame(10.13, Money::roundWithMode(10.121, 2, 'always_up'), 'even barely past .12, always_up still rounds up to .13');
        $this->assertSame(10.00, Money::roundWithMode(10.00, 2, 'always_up'), 'an already-exact value is never pushed to the next cent');
    }

    public function test_always_down_rounds_every_non_exact_value_down_regardless_of_distance(): void
    {
        $this->assertSame(10.12, Money::roundWithMode(10.129, 2, 'always_down'), 'even almost at .13, always_down still truncates to .12');
        $this->assertSame(10.00, Money::roundWithMode(10.00, 2, 'always_down'), 'an already-exact value is never pulled down a cent');
    }

    public function test_round_for_company_resolves_the_companys_own_configured_mode(): void
    {
        $company = Company::create(['name' => 'Rounding Co', 'slug' => 'rounding-'.uniqid(), 'rounding_mode' => 'always_up']);

        $this->assertSame(10.13, Money::roundForCompany(10.121, 2, $company->id));
    }

    public function test_round_for_company_falls_back_to_half_up_for_an_unknown_or_missing_company(): void
    {
        $this->assertSame(10.13, Money::roundForCompany(10.125, 2, null));
        $this->assertSame(10.13, Money::roundForCompany(10.125, 2, 999999));
    }
}
