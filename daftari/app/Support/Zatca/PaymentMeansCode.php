<?php

namespace App\Support\Zatca;

/**
 * cac:PaymentMeans/cbc:PaymentMeansCode (BT-81).
 *
 * BR-KSA-16 limits the value to a subset of UN/CEFACT code list 4461, and
 * ZATCA's published subset is 10 (in cash), 30 (credit transfer), 42
 * (payment to bank account) and 48 (bank card). "1" (instrument not defined)
 * is the neutral fallback used when no payment is on record yet or the method
 * has no counterpart — simulation clearance accepted it.
 */
class PaymentMeansCode
{
    public const NOT_DEFINED = '1';

    public static function forMethod(?string $method): string
    {
        return match ($method) {
            'cash' => '10',
            'bank_transfer' => '42',
            'card' => '48',
            default => self::NOT_DEFINED,
        };
    }
}
