<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GiftCardRedemption extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'gift_card_id', 'pos_sale_id', 'amount', 'reverted_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'reverted_at' => 'datetime'];
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(GiftCard::class, 'gift_card_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(PosSale::class, 'pos_sale_id');
    }
}
