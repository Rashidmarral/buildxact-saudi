<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The reason typed when a document is cancelled or voided. Optional by
 * default; companies can make it mandatory in Settings. It is written to the
 * audit trail, which is what the document's History panel shows.
 */
class VoidReason
{
    public static function resolve(?Request $request, Company $company): ?string
    {
        $reason = trim((string) $request?->input('reason', ''));

        if ($reason !== '' && mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => __('The reason may not be longer than 255 characters.')]);
        }

        if ($company->require_void_reason && mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => __('Enter a reason (at least 3 characters) for this.')]);
        }

        return $reason === '' ? null : $reason;
    }

    /** Appends the reason to an audit description. */
    public static function describe(string $description, ?string $reason): string
    {
        return $reason === null ? $description : $description.' — '.__('Reason: :reason', ['reason' => $reason]);
    }
}
