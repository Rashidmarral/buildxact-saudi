<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One item in one warehouse as it stood at the end of a given day. */
class InventorySnapshot extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'snapshot_date', 'item_id', 'warehouse_id', 'item_name', 'sku', 'warehouse_name', 'quantity', 'unit_cost', 'value'];

    protected function casts(): array
    {
        return [
            'snapshot_date' => 'date',
            'quantity' => 'decimal:4',
            'unit_cost' => 'decimal:4',
            'value' => 'decimal:2',
        ];
    }
}
