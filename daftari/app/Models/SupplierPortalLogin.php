<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** One-time magic-link login for the supplier self-service portal (same design as ClientPortalLogin). */
class SupplierPortalLogin extends Model
{
    public $timestamps = false;

    protected $fillable = ['supplier_id', 'token_hash', 'expires_at', 'used_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** Returns the RAW token (emailed once); only its hash is stored. */
    public static function issueFor(Supplier $supplier): string
    {
        $token = Str::random(64);

        self::create([
            'supplier_id' => $supplier->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(15),
            'created_at' => now(),
        ]);

        return $token;
    }

    /** Atomic check-and-set so a token can only ever be consumed once. */
    public static function consume(string $token): ?Supplier
    {
        $hash = hash('sha256', $token);

        $updated = self::where('token_hash', $hash)->whereNull('used_at')->where('expires_at', '>=', now())->update(['used_at' => now()]);
        if ($updated !== 1) {
            return null;
        }

        return self::where('token_hash', $hash)->first()?->supplier;
    }
}
