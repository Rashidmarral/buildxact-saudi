<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Validation\Rules\Password;

/**
 * A company's own password rules on top of the platform minimum of 8
 * characters: a longer minimum, mixed case + digit + symbol, and an optional
 * expiry that sends the user to change it.
 */
class PasswordPolicy
{
    public static function rule(?Company $company): Password
    {
        $rule = Password::min(max(8, (int) ($company?->password_min_length ?: 8)));

        if ($company?->password_require_complexity) {
            $rule = $rule->mixedCase()->numbers()->symbols();
        }

        return $rule;
    }

    public static function isExpired(?Company $company, ?\Carbon\CarbonInterface $changedAt): bool
    {
        $days = (int) ($company?->password_expiry_days ?? 0);

        return $days > 0 && $changedAt !== null && $changedAt->copy()->addDays($days)->isPast();
    }
}
