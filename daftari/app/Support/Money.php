<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Setting;
use Throwable;

/**
 * Formats an amount using a Currency record's own rules (decimal places,
 * decimal/thousands separators, symbol, symbol position) instead of the
 * "SAR " + number_format($x, 2) literal repeated across the app. Every
 * currency this formats through comes from the admin-managed `currencies`
 * table (Platform Settings → Currencies) — nothing here hardcodes SAR;
 * it's simply the seeded default currency, swappable like any other.
 */
class Money
{
    /** @var array<string, Currency> */
    private static array $cache = [];

    public static function format(float|int|string $amount, ?string $currencyCode = null, ?int $decimalsOverride = null): string
    {
        $amount = (float) $amount;
        $currency = static::resolve($currencyCode);

        $decimals = $decimalsOverride ?? ($currency?->decimal_places ?? 2);
        $decimalSep = $currency?->decimal_separator ?? '.';
        $thousandsSep = $currency?->thousands_separator ?? ',';
        $symbol = $currency?->symbol ?? ($currencyCode ?: static::defaultCode());
        $position = $currency?->symbol_position ?? 'before';

        $number = number_format($amount, $decimals, $decimalSep, $thousandsSep);

        return $position === 'after' ? "{$number} {$symbol}" : "{$symbol} {$number}";
    }

    /**
     * Just the number, formatted per the currency's own decimal/thousands
     * separators — no symbol. For places that already render the symbol
     * separately (e.g. a table column header labeled "Amount (SAR)").
     */
    public static function number(float|int|string $amount, ?string $currencyCode = null, ?int $decimalsOverride = null): string
    {
        $amount = (float) $amount;
        $currency = static::resolve($currencyCode);

        $decimals = $decimalsOverride ?? ($currency?->decimal_places ?? 2);

        return number_format($amount, $decimals, $currency?->decimal_separator ?? '.', $currency?->thousands_separator ?? ',');
    }

    /**
     * A document's "Balance due" extra_row — or, once payments exceed the
     * total, "Overpaid" instead. balanceDue() (Invoice/Bill/etc.) returns a
     * signed value that goes negative once payments exceed the total;
     * rendering that raw negative straight into "Balance due: -X" reads as
     * a diminished debt rather than what it actually is, a credit in the
     * payer's favor — confusing on a printed/emailed document.
     */
    public static function balanceRow(float $balanceDue): array
    {
        if ($balanceDue < -0.004) {
            return ['label' => __('Overpaid'), 'label_ar' => 'مبلغ زائد', 'value' => abs($balanceDue), 'emphasis' => true, 'variant' => 'green'];
        }

        return [
            'label' => __('Balance due'),
            'label_ar' => 'الرصيد المستحق',
            'value' => max($balanceDue, 0.0),
            'emphasis' => true,
            'variant' => $balanceDue > 0.004 ? 'red' : null,
        ];
    }

    public static function symbol(?string $currencyCode = null): string
    {
        return static::resolve($currencyCode)?->symbol ?? ($currencyCode ?: static::defaultCode());
    }

    public static function defaultCode(): string
    {
        return Setting::get('general_default_currency', config('daftari.default_currency', 'SAR'));
    }

    /** @var array<int, string> */
    private static array $roundingModeCache = [];

    /**
     * Rounds a line's vat_amount/line_total to $decimals places per the
     * owning company's configured rounding mode (Settings → Business →
     * Rounding mode) — 'half_up' (the default, matching plain round()'s
     * own behaviour exactly) if the company has none set, can't be
     * found, or $companyId is null, so a missing/unloaded relation never
     * throws here, just silently falls back to the pre-existing
     * behaviour every caller already relied on before this setting
     * existed.
     */
    public static function roundForCompany(float $amount, int $decimals, ?int $companyId): float
    {
        return static::roundWithMode($amount, $decimals, static::resolveRoundingMode($companyId));
    }

    /**
     * The four modes Hamly ERP's own "Rounding mode" setting offers,
     * matched exactly: half_up and half_even only change which way an
     * exact tie (…50) breaks — PHP's own round() already supports both
     * natively. always_up/always_down round every non-exact value up or
     * down respectively, regardless of which way it's actually closer to
     * — there's no native round() mode for that, so it's done by
     * scaling, clearing floating-point noise, then ceil()/floor()ing.
     */
    public static function roundWithMode(float $amount, int $decimals, string $mode): float
    {
        if ($mode === 'half_even') {
            return round($amount, $decimals, PHP_ROUND_HALF_EVEN);
        }

        if (! in_array($mode, ['always_up', 'always_down'], true)) {
            return round($amount, $decimals, PHP_ROUND_HALF_UP);
        }

        $factor = 10 ** $decimals;
        // Scaling introduces floating-point noise of its own — e.g.
        // 10.00 * 100 can come out as 999.9999999999999, not exactly
        // 1000 — rounding to a far higher precision first clears that
        // noise without discarding any real fractional remainder beyond
        // $decimals, so ceil()/floor() below see the true scaled value
        // rather than an artifact of float representation.
        $scaled = round($amount * $factor, 6);

        return ($mode === 'always_up' ? ceil($scaled) : floor($scaled)) / $factor;
    }

    private static function resolveRoundingMode(?int $companyId): string
    {
        if ($companyId === null) {
            return 'half_up';
        }

        if (array_key_exists($companyId, static::$roundingModeCache)) {
            return static::$roundingModeCache[$companyId];
        }

        try {
            $mode = Company::query()->whereKey($companyId)->value('rounding_mode');
        } catch (Throwable) {
            // rounding_mode column not migrated yet (fresh install
            // running an early artisan command) — same defensive
            // fallback as resolve()'s own currencies-table guard above.
            $mode = null;
        }

        return static::$roundingModeCache[$companyId] = in_array($mode, Company::ROUNDING_MODES, true) ? $mode : 'half_up';
    }

    /**
     * Clears the in-memory currency lookup cache. Only needed where the
     * underlying `currencies` rows can change out from under an
     * already-running process — namely tests, which reset the database
     * between cases but not this class's static state.
     */
    public static function clearCache(): void
    {
        static::$cache = [];
        static::$roundingModeCache = [];
    }

    private static function resolve(?string $code): ?Currency
    {
        $code = $code ?: static::defaultCode();

        if (array_key_exists($code, static::$cache)) {
            return static::$cache[$code];
        }

        try {
            return static::$cache[$code] = Currency::query()->where('code', $code)->first();
        } catch (Throwable) {
            // currencies table not migrated yet (fresh install running an
            // early artisan command) — fall back to hardcoded 2dp/./, so
            // callers never see a crash, just the pre-Currency-table look.
            return static::$cache[$code] = null;
        }
    }
}
