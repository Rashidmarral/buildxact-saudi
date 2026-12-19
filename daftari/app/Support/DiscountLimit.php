<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * An optional company cap on how much discount a document may carry. Anyone
 * can save a document at or under the cap; going over it needs a user who can
 * approve (the owner, or a role with the Approvals permission), so a
 * salesperson cannot give away margin on their own.
 */
class DiscountLimit
{
    /**
     * Whole-document discount as a percentage of the list value: every line's
     * discount plus the document-level discount, over what the lines would
     * have cost at list price.
     *
     * @param  array<int, array<string, mixed>>  $items  rows after LineDiscount::normalizeRows()
     */
    public static function effectivePercent(array $items, ?string $overallType, $overallValue): float
    {
        $gross = 0.0;
        $net = 0.0;

        foreach ($items as $row) {
            $qty = (float) ($row['quantity'] ?? 0);
            $unit = (float) ($row['unit_price'] ?? 0);
            $list = (float) ($row['list_price'] ?? 0) > 0 ? (float) $row['list_price'] : $unit;
            $gross += $qty * $list;
            $net += $qty * $unit;
        }

        if ($gross <= 0) {
            return 0.0;
        }

        $overall = (float) $overallValue > 0
            ? ($overallType === 'percentage' ? $net * min((float) $overallValue, 100) / 100 : min((float) $overallValue, $net))
            : 0.0;

        return round(($gross - ($net - $overall)) / $gross * 100, 2);
    }

    /**
     * @throws ValidationException when the document is over the cap and this user cannot approve it
     */
    public static function enforce(User $user, array $items, ?string $overallType, $overallValue): void
    {
        $company = $user->company;

        if (! $company || ! $company->max_discount_enabled || (float) $company->max_discount_percent <= 0) {
            return;
        }

        $cap = (float) $company->max_discount_percent;
        $percent = self::effectivePercent($items, $overallType, $overallValue);

        if ($percent <= $cap + 0.004 || $user->hasPermission('approvals')) {
            return;
        }

        throw ValidationException::withMessages([
            'discount_value' => __('This document carries a :percent% discount, above the :cap% limit. Ask a manager to apply a bigger discount.', [
                'percent' => rtrim(rtrim(number_format($percent, 2), '0'), '.'),
                'cap' => rtrim(rtrim(number_format($cap, 2), '0'), '.'),
            ]),
        ]);
    }
}
