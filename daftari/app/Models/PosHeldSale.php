<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A till sale a cashier set aside to serve someone else. It is only a saved
 * cart: nothing is posted, no stock moves and no number is used until it is
 * resumed and completed through the normal checkout.
 */
class PosHeldSale extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'pos_register_id', 'user_id', 'label', 'lines', 'total'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'total' => 'decimal:2'];
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'pos_register_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
