<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** "Buy at least min_quantity, pay this unit price" for one item on one price list. */
class PriceListBreak extends Model
{
    protected $fillable = ['price_list_id', 'item_id', 'min_quantity', 'price'];

    protected function casts(): array
    {
        return ['min_quantity' => 'decimal:2', 'price' => 'decimal:2'];
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * Parse "10:45, 100:42" into [[10.0, 45.0], [100.0, 42.0]] (ascending, no
     * duplicate quantities). Returns null when the text is malformed.
     */
    public static function parse(?string $text): ?array
    {
        $text = trim((string) $text);
        if ($text === '') {
            return [];
        }

        $tiers = [];
        foreach (preg_split('/[,;\n]+/', $text) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (! preg_match('/^(\d+(?:\.\d+)?)\s*[:=]\s*(\d+(?:\.\d+)?)$/', $part, $m)) {
                return null;
            }
            $qty = round((float) $m[1], 2);
            if ($qty <= 0 || isset($tiers[(string) $qty])) {
                return null;
            }
            $tiers[(string) $qty] = [$qty, round((float) $m[2], 2)];
        }

        if (count($tiers) > 10) {
            return null;
        }
        ksort($tiers, SORT_NUMERIC);

        return array_values($tiers);
    }
}
