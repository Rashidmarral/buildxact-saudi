<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RfqSupplier extends Model
{
    protected $fillable = [
        'rfq_id', 'supplier_id', 'status', 'emailed_at', 'emailed_to', 'quote_reference', 'valid_until',
        'delivery_days', 'notes', 'quoted_at',
    ];

    protected function casts(): array
    {
        return ['emailed_at' => 'datetime', 'quoted_at' => 'datetime', 'valid_until' => 'date'];
    }

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(Rfq::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function quoteLines(): HasMany
    {
        return $this->hasMany(RfqQuoteLine::class);
    }
}
