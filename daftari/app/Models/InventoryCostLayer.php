<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** One purchase receipt of an item, consumed oldest-first when FIFO costing is on. */
class InventoryCostLayer extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'item_id', 'bill_id', 'credit_note_id', 'received_at', 'unit_cost', 'quantity_received', 'quantity_remaining'];

    protected function casts(): array
    {
        return ['received_at' => 'date', 'unit_cost' => 'float', 'quantity_received' => 'float', 'quantity_remaining' => 'float'];
    }
}
