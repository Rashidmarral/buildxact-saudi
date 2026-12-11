<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierRating extends Model
{
    use BelongsToCompany;

    public const CRITERIA = ['quality', 'delivery', 'price', 'service'];

    protected $fillable = ['company_id', 'supplier_id', 'rated_by', 'rated_on', 'quality', 'delivery', 'price', 'service', 'comment'];

    protected function casts(): array
    {
        return ['rated_on' => 'date'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function rater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rated_by');
    }

    public function average(): float
    {
        return round(($this->quality + $this->delivery + $this->price + $this->service) / 4, 1);
    }
}
