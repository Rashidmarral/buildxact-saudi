<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class FixedAsset extends Model
{
    use BelongsToCompany;

    /** Routes by the document's own number, not the internal id — see Invoice::getRouteKeyName(). */
    public function getRouteKeyName(): string
    {
        return 'asset_code';
    }

    protected $fillable = [
        'company_id', 'created_by', 'account_id', 'bank_account_id', 'branch_id', 'linked_bill_item_id',
        'asset_code', 'name', 'serial_number', 'category', 'fixed_asset_category_id',
        'acquisition_date', 'acquisition_cost', 'salvage_value', 'useful_life_years',
        'depreciation_method', 'accumulated_depreciation', 'status', 'disposed_at', 'disposal_proceeds', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'acquisition_date' => 'date',
            'disposed_at' => 'date',
            'acquisition_cost' => 'decimal:2',
            'salvage_value' => 'decimal:2',
            'accumulated_depreciation' => 'decimal:2',
            'disposal_proceeds' => 'decimal:2',
        ];
    }

    public function linkedBillItem(): BelongsTo
    {
        return $this->belongsTo(BillItem::class);
    }

    protected static function booted(): void
    {
        static::creating(function (FixedAsset $asset) {
            if (empty($asset->asset_code) && $asset->company_id) {
                $asset->asset_code = static::generateAssetCode($asset->company_id);
            }
        });
    }

    /**
     * A per-company sequential counter (Company::nextAssetNumber()), not
     * a random code — so a newly registered asset's code sorts after
     * every existing one instead of landing at a random point in the
     * list, the same reasoning as every other document's own numbering.
     */
    public static function generateAssetCode(int $companyId): string
    {
        return Company::query()->whereKey($companyId)->firstOrFail()->nextAssetNumber();
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function fixedAssetCategory(): BelongsTo
    {
        return $this->belongsTo(FixedAssetCategory::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The new list-based category when set; the old free-text column
     * for a row the backfill migration couldn't match (shouldn't happen
     * in practice, but a direct DB edit could still leave one that way)
     * or simply hasn't been given one at all.
     */
    public function categoryLabel(): ?string
    {
        return $this->fixedAssetCategory?->name ?? $this->category;
    }

    public function depreciableBase(): float
    {
        return max(0, (float) $this->acquisition_cost - (float) $this->salvage_value);
    }

    /**
     * Even split across the asset's useful life in months — the only
     * method this register supports (see the migration's note on why).
     */
    public function monthlyDepreciation(): float
    {
        $months = max(1, $this->useful_life_years * 12);

        return round($this->depreciableBase() / $months, 2);
    }

    public function netBookValue(): float
    {
        return round((float) $this->acquisition_cost - (float) $this->accumulated_depreciation, 2);
    }

    public function remainingDepreciable(): float
    {
        return max(0, $this->depreciableBase() - (float) $this->accumulated_depreciation);
    }

    public function isFullyDepreciated(): bool
    {
        return $this->remainingDepreciable() <= 0.005;
    }
}
