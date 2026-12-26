<?php

namespace App\Support\Zatca;

use App\Models\Item;

/**
 * ZATCA (EN16931 BR-CL-23) accepts only UN/ECE Recommendation 20 codes in
 * InvoicedQuantity/@unitCode. Units and items carry a free-typed code from
 * older imports and the API, so whatever reaches the XML is normalised
 * here: a known code passes, a common misspelling is mapped, anything
 * else falls back to "PCE" rather than sending a code ZATCA would reject.
 */
class UnitCode
{
    private const ALIASES = [
        'PCS' => 'PCE', 'PC' => 'PCE', 'PIECE' => 'PCE', 'UNIT' => 'PCE', 'UNITS' => 'PCE', 'NOS' => 'PCE', 'NO' => 'PCE', 'H87' => 'H87',
        'KG' => 'KGM', 'KGS' => 'KGM', 'G' => 'GRM', 'GM' => 'GRM',
        'L' => 'LTR', 'LT' => 'LTR', 'LITER' => 'LTR', 'M' => 'MTR', 'MT' => 'MTR', 'M2' => 'MTK', 'SQM' => 'MTK', 'M3' => 'MTQ',
        'HR' => 'HUR', 'HRS' => 'HUR', 'HOUR' => 'HUR', 'DAYS' => 'DAY', 'MONTH' => 'MON',
        'BOX' => 'BX', 'CTN' => 'CT', 'CARTON' => 'CT', 'PACK' => 'PK', 'BAG' => 'BG', 'TON' => 'TNE', 'TONNE' => 'TNE',
        'SERVICE' => 'E48', 'SRV' => 'E48', 'EACH' => 'EA',
    ];

    /** Codes accepted as-is besides the ones the unit picker offers. */
    private const EXTRA = ['H87', 'LS', 'LM', 'PA', 'RO', 'ROL', 'SET', 'PR', 'KTM', 'MLT', 'CMT', 'MMT'];

    public static function normalize(?string $code): string
    {
        $code = strtoupper(trim((string) $code));

        if ($code === '') {
            return 'PCE';
        }

        if (isset(Item::UNIT_CODES[$code]) || in_array($code, self::EXTRA, true)) {
            return $code;
        }

        return self::ALIASES[$code] ?? 'PCE';
    }

    /** The picker's valid codes, for validation rules. */
    public static function allowed(): array
    {
        return array_values(array_unique(array_merge(array_keys(Item::UNIT_CODES), self::EXTRA)));
    }
}
