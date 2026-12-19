<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Per-item-line discount on invoices and quotations.
 *
 * The form submits `unit_price` as the price BEFORE discount, plus an
 * optional `discount_type` (fixed amount per unit, or percent) and
 * `discount_value`. normalizeRows() turns that into the storage contract
 * every downstream calculation already relies on: `unit_price` is the net
 * price actually charged, while `list_price` / `discount_type` /
 * `discount_value` only remember what was entered so documents can show it.
 */
class LineDiscount
{
    public const TYPES = ['fixed', 'percent'];

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function normalizeRows(array $rows, bool $allowed = true): array
    {
        foreach ($rows as $i => $row) {
            // With the company setting off, any submitted discount is
            // ignored and the typed price is charged as is.
            $rows[$i] = $allowed ? self::normalizeRow($row, $i) : array_merge($row, ['list_price' => null, 'discount_type' => null, 'discount_value' => null]);
        }

        return $rows;
    }

    public static function normalizeRow(array $row, int|string $index = 0): array
    {
        $list = round((float) ($row['unit_price'] ?? 0), 2);
        $value = round((float) ($row['discount_value'] ?? 0), 2);
        $type = $row['discount_type'] ?? 'fixed';

        if ($value <= 0 || $list <= 0) {
            return array_merge($row, ['list_price' => null, 'discount_type' => null, 'discount_value' => null]);
        }

        if (! in_array($type, self::TYPES, true)) {
            $type = 'fixed';
        }

        if ($type === 'percent') {
            if ($value > 100) {
                throw ValidationException::withMessages(["items.$index.discount_value" => __('A percentage discount cannot be more than 100%.')]);
            }
            $net = round($list * (1 - $value / 100), 2);
        } else {
            if ($value > $list) {
                throw ValidationException::withMessages(["items.$index.discount_value" => __('The discount cannot be more than the item price.')]);
            }
            $net = round($list - $value, 2);
        }

        return array_merge($row, [
            'unit_price' => $net,
            'list_price' => $list,
            'discount_type' => $type,
            'discount_value' => $value,
        ]);
    }

    /** The price the user typed (before discount) for populating a form row. */
    public static function formPrice(object $line): float
    {
        return (float) ($line->list_price ?? $line->unit_price);
    }
}
