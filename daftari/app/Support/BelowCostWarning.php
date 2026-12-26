<?php

namespace App\Support;

use App\Models\Item;
use App\Models\User;

/**
 * Optional heads-up (never a block) when a document line is priced below the
 * item's purchase price after its line discount and its share of any overall
 * discount. Flashed as a warning on the page the user lands on after saving.
 */
class BelowCostWarning
{
    /** @param  array<int, array<string, mixed>>  $items  rows after LineDiscount::normalizeRows() */
    public static function flash(User $user, array $items, ?string $overallType, $overallValue): void
    {
        if (! $user->company?->warn_below_cost) {
            return;
        }

        $names = self::belowCost($items, $overallType, $overallValue);

        if ($names !== []) {
            session()->flash('warning', trans_choice(':names is priced below cost.|:names are priced below cost.', count($names), [
                'names' => implode(', ', array_slice($names, 0, 3)).(count($names) > 3 ? '…' : ''),
            ]));
        }
    }

    /** @return list<string> */
    public static function belowCost(array $items, ?string $overallType, $overallValue): array
    {
        $ids = collect($items)->pluck('item_id')->filter()->unique()->all();

        if ($ids === []) {
            return [];
        }

        $net = collect($items)->sum(fn ($r) => (float) ($r['quantity'] ?? 0) * (float) ($r['unit_price'] ?? 0));
        $overall = (float) $overallValue > 0 && $net > 0
            ? ($overallType === 'percentage' ? $net * min((float) $overallValue, 100) / 100 : min((float) $overallValue, $net))
            : 0.0;
        $factor = $net > 0 ? ($net - $overall) / $net : 1.0;

        $costs = Item::whereIn('id', $ids)->pluck('purchase_price', 'id');
        $below = [];

        foreach ($items as $row) {
            $cost = (float) ($costs[$row['item_id'] ?? 0] ?? 0);

            if ($cost > 0 && round((float) ($row['unit_price'] ?? 0) * $factor, 2) < $cost) {
                $below[] = (string) ($row['description'] ?? __('An item'));
            }
        }

        return array_values(array_unique($below));
    }
}
