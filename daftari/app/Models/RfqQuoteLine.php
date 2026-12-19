<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RfqQuoteLine extends Model
{
    protected $fillable = ['rfq_supplier_id', 'rfq_item_id', 'unit_price'];

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(RfqSupplier::class, 'rfq_supplier_id');
    }
}
