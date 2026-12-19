<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/** How much of which layer an invoice used up, so cancelling the invoice can give it back. */
class InventoryCostConsumption extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'invoice_id', 'layer_id', 'item_id', 'quantity', 'unit_cost'];

    protected function casts(): array
    {
        return ['quantity' => 'float', 'unit_cost' => 'float'];
    }
}
