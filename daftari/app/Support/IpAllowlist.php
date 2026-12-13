<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A company's sign-in IP allowlist: one IPv4/IPv6 address or CIDR range per
 * line ("203.0.113.7", "10.1.0.0/16", "2001:db8::/32"). Blank lines and
 * "#" comments are ignored. An empty list means no restriction.
 */
class IpAllowlist
{
    /** @return string[] */
    public static function entries(?string $list): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) $list) as $line) {
            $line = trim(preg_replace('/\s*#.*$/', '', $line));
            if ($line !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }

    public static function isValidEntry(string $entry): bool
    {
        if (filter_var($entry, FILTER_VALIDATE_IP)) {
            return true;
        }
        if (! str_contains($entry, '/')) {
            return false;
        }
        [$ip, $mask] = explode('/', $entry, 2);
        if (! filter_var($ip, FILTER_VALIDATE_IP) || ! ctype_digit($mask)) {
            return false;
        }

        return (int) $mask <= (str_contains($ip, ':') ? 128 : 32);
    }

    /** Entries that are not a valid IP or CIDR. @return string[] */
    public static function invalid(?string $list): array
    {
        return array_values(array_filter(self::entries($list), fn ($e) => ! self::isValidEntry($e)));
    }

    public static function allows(?string $list, string $ip): bool
    {
        $entries = self::entries($list);

        return $entries === [] || IpUtils::checkIp($ip, $entries);
    }
}
