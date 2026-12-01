<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FixedAssetCategory extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'name', 'name_ar', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function fixedAssets(): HasMany
    {
        return $this->hasMany(FixedAsset::class);
    }

    /**
     * A reasonable starting list for a construction/contracting company —
     * the common ones (Vehicles, Equipment, ...) alongside several that
     * come up rarely but still need their own line when they do (Land,
     * Camp & Accommodation Equipment, ...), so a company isn't typing
     * every category from scratch on day one. Idempotent and additive —
     * safe to call on every visit to the create/edit form, same pattern
     * as Account::seedSystemAccounts(): only ever adds a missing default,
     * never touches one the company already renamed, deactivated, or
     * added themselves.
     */
    public static function seedDefaults(int $companyId): void
    {
        $defaults = [
            'Vehicles', 'Heavy Equipment & Machinery', 'Computers & IT Equipment',
            'Office Furniture & Fixtures', 'Office Equipment', 'Tools & Small Equipment',
            'Buildings', 'Leasehold Improvements',
            // Rarer, but a real line item for some companies.
            'Land', 'Software & Licenses', 'Generators & Power Equipment',
            'Camp & Accommodation Equipment', 'Communication & Networking Equipment',
            'Scaffolding & Formwork',
        ];

        $existing = static::where('company_id', $companyId)->pluck('name')->all();

        foreach (array_diff($defaults, $existing) as $name) {
            static::create(['company_id' => $companyId, 'name' => $name]);
        }
    }
}
