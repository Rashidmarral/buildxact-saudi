<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to an item's quantity in a warehouse. Written by ItemStock's
 * model events (see App\Services\Inventory\StockMovementRecorder); read by
 * the stock card report. Rows are never edited — a correction is a new
 * movement in the opposite direction.
 */
class StockMovement extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $fillable = [
        'company_id', 'item_id', 'warehouse_id', 'quantity_delta', 'balance_after',
        'reason', 'source_type', 'source_id', 'user_id', 'created_at',
    ];

    protected function casts(): array
    {
        return ['quantity_delta' => 'float', 'balance_after' => 'float', 'created_at' => 'datetime'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
