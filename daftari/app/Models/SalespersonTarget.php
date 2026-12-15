<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A monthly net-sales target (before VAT, base currency) for one salesperson. */
class SalespersonTarget extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'salesperson_id', 'year', 'month', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(Salesperson::class);
    }
}
