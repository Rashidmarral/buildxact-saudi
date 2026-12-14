<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * A stored rate to the company's own currency. Documents still carry their
 * own typed rate; these only prefill the form and can always be overridden.
 */
class ExchangeRate extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'currency', 'rate', 'rate_date', 'source'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:6', 'rate_date' => 'date'];
    }

    /** Latest stored rate per currency code, e.g. ['USD' => 3.75]. */
    public static function latestMap(int $companyId): array
    {
        return static::withoutGlobalScopes()->where('company_id', $companyId)
            ->orderBy('rate_date')->orderBy('id')->get()
            ->mapWithKeys(fn (self $r) => [$r->currency => (float) $r->rate])
            ->all();
    }
}
