<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosReturnItem extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'pos_return_id', 'pos_sale_item_id', 'item_id', 'quantity', 'line_net', 'line_vat'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'line_net' => 'decimal:2', 'line_vat' => 'decimal:2'];
    }

    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(PosSaleItem::class, 'pos_sale_item_id');
    }
}
