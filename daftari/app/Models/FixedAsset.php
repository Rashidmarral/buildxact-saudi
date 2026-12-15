<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class FixedAsset extends Model
{
    use BelongsToCompany;

    /**
     * "Automated fixed-asset depreciation with multiple methods" —
     * depreciation_method has been a real column since this register's
     * very first migration ("Straight-line only for v1 ... reducing-
     * balance ... would need a real per-method schedule engine, not a
     * one-line rate"), but nothing ever read it; every asset depreciated
     * straight-line regardless of its value. DECLINING_BALANCE is the
     * standard 200% (double) declining-balance rate — the same default
     * Daftra/Qoyod/Odoo all ship — applied monthly against the asset's
     * CURRENT net book value rather than a flat fraction of its original
     * cost, which is what actually makes it "declining."
     */
    public const DEPRECIATION_METHODS = ['straight_line', 'declining_balance'];

    /** Routes by the document's own number, not the internal id — see Invoice::getRouteKeyName(). */
    public function getRouteKeyName(): string
    {
        return 'asset_code';
    }

    protected $fillable = [
        'company_id', 'created_by', 'account_id', 'bank_account_id', 'branch_id', 'linked_bill_item_id',
        'asset_code', 'name', 'serial_number', 'category', 'fixed_asset_category_id',
        'acquisition_date', 'acquisition_cost', 'salvage_value', 'useful_life_years',
        'depreciation_method', 'accumulated_depreciation', 'depreciation_opening_date', 'impairment_total', 'post_impairment_monthly', 'status', 'disposed_at', 'disposal_proceeds', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'acquisition_date' => 'date',
            'disposed_at' => 'date',
            'depreciation_opening_date' => 'date',
            'acquisition_cost' => 'decimal:2',
            'salvage_value' => 'decimal:2',
            'accumulated_depreciation' => 'decimal:2',
            'impairment_total' => 'decimal:2',
            'post_impairment_monthly' => 'decimal:2',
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

    public function transfers(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(FixedAssetTransfer::class)->orderByDesc('transferred_at')->orderByDesc('id');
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
     * Straight-line: an even split across the asset's useful life in
     * months. Declining-balance: see decliningBalanceMonthlyDepreciation()
     * below — its amount depends on accumulated_depreciation so far, so
     * unlike straight-line it is never a flat, precomputable figure.
     */
    public function monthlyDepreciation(): float
    {
        if ($this->depreciation_method === 'declining_balance') {
            return $this->decliningBalanceMonthlyDepreciation();
        }

        // After an impairment the remaining depreciable amount is spread over
        // the remaining life — fixed at that moment (see impair()).
        if ($this->post_impairment_monthly !== null) {
            return (float) $this->post_impairment_monthly;
        }

        $months = max(1, $this->useful_life_years * 12);

        return round($this->depreciableBase() / $months, 2);
    }

    /**
     * Standard 200% (double) declining-balance: an annual rate of
     * 2 / useful_life_years applied monthly against the CURRENT net book
     * value (acquisition_cost - accumulated_depreciation so far), not a
     * fixed fraction of the original cost — that's what makes each
     * month's charge smaller than the last. Clamped to whatever remains
     * above the salvage-value floor, so the asset is never depreciated
     * below it even as the declining charge asymptotically approaches
     * (but never quite reaches) zero on its own.
     */
    private function decliningBalanceMonthlyDepreciation(): float
    {
        $monthlyRate = (2 / max(1, $this->useful_life_years)) / 12;
        $amount = round($this->netBookValue() * $monthlyRate, 2);

        return min($amount, $this->remainingDepreciable());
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

    /**
     * What SHOULD have accumulated after $monthsElapsed of depreciation
     * run every month without a gap, from a clean acquisition-cost
     * baseline — used only to detect an asset that fell behind
     * (CompanyAuditService::depreciationPostedCheck()), never to post
     * anything itself. Straight-line's monthly charge never changes, so
     * this is just that flat figure times the month count, same as
     * before declining-balance existed; a declining-balance charge
     * shrinks every month as the simulated net book value shrinks, so it
     * has to be walked month by month — multiplying monthlyDepreciation()
     * (which reflects the CURRENT, already-posted net book value, not a
     * day-one baseline) by an elapsed-month count would give a
     * nonsensical figure for it.
     */
    public function expectedAccumulatedDepreciation(int $monthsElapsed): float
    {
        $cappedMonths = min($monthsElapsed, max(1, $this->useful_life_years * 12));

        if ($this->depreciation_method !== 'declining_balance') {
            return min($this->depreciableBase(), round($this->monthlyDepreciation() * $cappedMonths, 2));
        }

        $monthlyRate = (2 / max(1, $this->useful_life_years)) / 12;
        $baseCost = (float) $this->acquisition_cost;
        $accumulated = 0.0;

        for ($i = 0; $i < $cappedMonths; $i++) {
            $remaining = max(0, $baseCost - $accumulated - (float) $this->salvage_value);

            if ($remaining <= 0.005) {
                break;
            }

            $accumulated += min(round(($baseCost - $accumulated) * $monthlyRate, 2), $remaining);
        }

        return round($accumulated, 2);
    }
}
