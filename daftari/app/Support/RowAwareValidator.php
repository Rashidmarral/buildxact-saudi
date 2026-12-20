<?php

namespace App\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * Names the field in a validation message even when it sits inside a repeated
 * block such as "items.2.quantity". Laravel's default prints that raw path
 * ("items.2.quantity"); this prints the field's translated name plus its row,
 * for example "Quantity (Row 3)" or "الكمية (السطر 3)".
 */
class RowAwareValidator extends Validator
{
    public function getDisplayableAttribute($attribute)
    {
        $named = parent::getDisplayableAttribute($attribute);

        // Laravel fell through to its raw-path default — nothing translated it.
        if ($named !== str_replace('_', ' ', Str::snake($attribute))) {
            return $named;
        }

        if (! preg_match('/^(?:.+\.)?(\d+)\.([^.]+)$/', (string) $attribute, $m)) {
            return $named;
        }

        $field = parent::getDisplayableAttribute($m[2]);

        return $field.' ('.__('Row :n', ['n' => (int) $m[1] + 1]).')';
    }
}
