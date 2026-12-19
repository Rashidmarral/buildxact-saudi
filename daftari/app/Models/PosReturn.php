<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Items handed back against a POS sale: restocked, refunded from the till, and credited by a credit note. */
class PosReturn extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'pos_sale_id', 'shift_id', 'credit_note_id', 'refund_method', 'total', 'reason', 'created_by'];

    protected function casts(): array
    {
        return ['total' => 'decimal:2'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(PosSale::class, 'pos_sale_id');
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PosReturnItem::class);
    }
}
