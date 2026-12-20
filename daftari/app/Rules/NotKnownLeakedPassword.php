<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Http;

/**
 * Rejects a password that appears in a public breach list. Only the first
 * five characters of the password's SHA-1 are sent (the "range" API's
 * k-anonymity scheme), never the password and nothing about the user. It
 * fails OPEN: a slow or unreachable service must never block a signup, so
 * the call has a short timeout and any error simply lets the password pass.
 */
class NotKnownLeakedPassword implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! config('daftari.check_leaked_passwords') || ! is_string($value) || $value === '') {
            return;
        }

        $hash = strtoupper(sha1($value));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);

        try {
            $response = Http::timeout(3)
                ->withHeaders(['Add-Padding' => 'true'])
                ->get('https://api.pwnedpasswords.com/range/'.$prefix);

            if (! $response->successful()) {
                return;
            }

            foreach (explode("\n", $response->body()) as $line) {
                [$candidate, $count] = array_pad(explode(':', trim($line), 2), 2, '0');

                // Padding rows carry a count of 0 and are not real matches.
                if ((int) $count > 0 && hash_equals($suffix, strtoupper(trim($candidate)))) {
                    $fail(__('This password has appeared in a known data breach. Choose a different one.'));

                    return;
                }
            }
        } catch (\Throwable) {
            // Fail open — see the class docblock.
        }
    }
}
