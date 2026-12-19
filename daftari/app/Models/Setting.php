<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * A flat key/value store for platform-wide config that a super admin needs
 * to change at runtime (trial length, support email, maintenance mode) —
 * distinct from config/daftari.php, which stays as the deploy-time default
 * every key here falls back to until an admin overrides it.
 *
 * "system is working very slow now... on going any page" — get() is read
 * by several globally-registered middleware (CheckMaintenanceMode,
 * SetLocale, SetTimezone) on every single request regardless of route,
 * so an uncached row lookup here meant every page load paid for 2-4 extra
 * database round trips before the real request logic ever ran. Cached
 * indefinitely per key and invalidated by set() on write — same pattern
 * as DbOverlayTranslationLoader's own cache. The cached value is the raw
 * (still-encrypted, if applicable) row, never the decrypted plaintext —
 * decryption happens fresh on every read — so a secret never sits
 * decrypted in the cache store.
 */
class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'is_encrypted'];

    protected function casts(): array
    {
        return [
            'is_encrypted' => 'boolean',
        ];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        // Wrapped in an array (never the bare row) so a genuinely absent
        // setting still caches as "checked, not found" rather than null —
        // Cache::rememberForever() re-runs its callback on every call for
        // a cached value of null, which would otherwise mean the single
        // most common case (a key nobody has ever overridden) gets no
        // caching benefit at all.
        $cached = Cache::rememberForever(self::cacheKey($key), function () use ($key) {
            $row = self::query()->where('key', $key)->first(['value', 'is_encrypted']);

            return $row ? ['value' => $row->value, 'is_encrypted' => $row->is_encrypted] : ['value' => null, 'is_encrypted' => false];
        });

        if ($cached['value'] === null) {
            return $default;
        }

        if (! $cached['is_encrypted']) {
            return $cached['value'];
        }

        try {
            return Crypt::decryptString($cached['value']);
        } catch (DecryptException) {
            // A changed APP_KEY (or corrupted row) makes an encrypted value
            // unreadable — fail back to the default rather than a 500, same
            // as every other outbound-integration failure mode in this app.
            return $default;
        }
    }

    public static function set(string $key, mixed $value, bool $encrypted = false): void
    {
        self::query()->updateOrCreate(['key' => $key], [
            'value' => $encrypted && $value !== null && $value !== '' ? Crypt::encryptString((string) $value) : $value,
            'is_encrypted' => $encrypted,
        ]);

        Cache::forget(self::cacheKey($key));
    }

    private static function cacheKey(string $key): string
    {
        return 'setting:'.$key;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $value = self::get($key);

        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Whether $key currently holds a real (non-empty) value — used by
     * settings screens to show "•••• configured" for a secret instead of
     * ever re-displaying or re-transmitting it to the browser.
     */
    public static function isConfigured(string $key): bool
    {
        return filled(self::get($key));
    }
}
