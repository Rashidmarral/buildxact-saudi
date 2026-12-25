<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBilingualName;
use App\Models\Concerns\HasCustomFields;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Item extends Model
{
    use BelongsToCompany, HasBilingualName, HasCustomFields, \App\Models\Concerns\RecordsChanges;

    public function changeLogMoney(): array
    {
        return ['unit_price', 'purchase_price'];
    }

    public function changeLogFields(): array
    {
        return [
            'name' => __('Name'), 'sku' => __('SKU'), 'barcode' => __('Barcode'), 'unit_price' => __('Selling price'),
            'purchase_price' => __('Purchase price'), 'vat_rate' => __('VAT rate'), 'is_active' => __('Active'),
            'track_inventory' => __('Track inventory'), 'item_type' => __('Type'), 'reorder_point' => __('Reorder point'),
        ];
    }

    /**
     * The invoice/quotation/bill/purchase-order unit picker only enables
     * once the selected item has at least one unit (see
     * resources/views/user/invoices/form.blade.php's populateUnitOptions),
     * so an item saved without a base_unit_id is permanently stuck with a
     * disabled picker on every document form. That requirement kept
     * getting patched per write path instead of guaranteed once — the item
     * form (ItemController::validated()), then CSV import, then two
     * separate one-off backfill migrations for whatever was already in the
     * database at the time — and kept resurfacing every time a new path
     * bypassed all of them: real customer catalogs loaded via a seeder
     * (ZubaidiProductsSeeder), the six starter items in DemoSeeder, and any
     * future one. This event guarantees it at the model level instead, so
     * every current and future way of creating or updating an Item —
     * Eloquent create/update/updateOrCreate, from a controller, a seeder,
     * or anywhere else — leaves it with a real base_unit_id. Hooked on
     * both creating and updating (rather than the single saving event)
     * because BelongsToCompany's own creating listener is what fills in
     * company_id for a plain Item::create() call with no company_id
     * given; saving fires before creating, so it would run too early to
     * see the company this item belongs to.
     */
    protected static function booted(): void
    {
        $assignDefaultBaseUnit = function (self $item) {
            if ($item->base_unit_id) {
                return;
            }

            $item->base_unit_id = static::resolveDefaultBaseUnitId($item->company_id, $item->unit_code);
        };

        static::creating($assignDefaultBaseUnit);
        static::updating($assignDefaultBaseUnit);
    }

    /**
     * Prefers a unit whose code matches the item's own (legacy) unit_code
     * text, falling back to the company's Piece (PCE) unit — seeding the
     * company's default unit set first if it has none at all yet, which
     * can happen for a company created before units existed, or one whose
     * items are being written directly (a seeder) without ever visiting
     * the app first.
     */
    public static function resolveDefaultBaseUnitId(?int $companyId, ?string $unitCode = null): ?int
    {
        if (! $companyId) {
            return null;
        }

        if (! Unit::where('company_id', $companyId)->exists()) {
            Unit::seedDefaults($companyId);
        }

        if ($unitCode) {
            $matched = Unit::where('company_id', $companyId)
                ->whereRaw('UPPER(code) = ?', [strtoupper($unitCode)])
                ->value('id');

            if ($matched) {
                return $matched;
            }
        }

        return Unit::where('company_id', $companyId)->where('code', 'PCE')->value('id');
    }

    public const CUSTOM_FIELD_ENTITY_TYPE = 'item';

    public const TRACKING_TYPES = ['none', 'lot', 'serial'];

    public const UNIT_CODES = [
        'PCE' => 'Piece',
        'KGM' => 'Kilogram',
        'GRM' => 'Gram',
        'LTR' => 'Litre',
        'MTR' => 'Metre',
        'MTK' => 'Square metre',
        'MTQ' => 'Cubic metre',
        'BX' => 'Box',
        'CT' => 'Carton',
        'PK' => 'Pack',
        'HUR' => 'Hour',
        'DAY' => 'Day',
        'MON' => 'Month',
        'EA' => 'Each',
        'BG' => 'Bag',
        'TNE' => 'Tonne',
        'CA' => 'Can',
        'DZN' => 'Dozen',
        'E48' => 'Service unit',
        'SET' => 'Set',
        'PR' => 'Pair',
    ];

    protected $fillable = [
        'company_id', 'name', 'name_ar', 'description', 'sku', 'barcode', 'category', 'compatibility_notes',
        'expiry_date', 'item_type', 'unit', 'unit_code', 'image_path', 'base_unit_id',
        'unit_price', 'purchase_price', 'expense_account_id', 'vat_rate', 'is_active', 'track_inventory', 'reorder_point', 'tracking_type',
        'is_kit', 'parent_item_id', 'variant_label',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'track_inventory' => 'boolean',
            'expiry_date' => 'date',
            'is_kit' => 'boolean',
        ];
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(ItemStock::class);
    }

    public function lots(): HasMany
    {
        return $this->hasMany(ItemLot::class);
    }

    public function isLotOrSerialTracked(): bool
    {
        return in_array($this->tracking_type, ['lot', 'serial'], true);
    }

    /**
     * The items this kit expands into on sale — see
     * User\InvoiceController::applyStock(), which deducts each component's
     * own stock (quantity per one unit of the kit, times the invoice
     * line's quantity) instead of the kit item's own stock, since a kit
     * never carries an ItemStock row of its own.
     */
    public function kitComponents(): HasMany
    {
        return $this->hasMany(ItemKitComponent::class, 'kit_item_id');
    }

    public function parentItem(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'parent_item_id');
    }

    /**
     * Other items sharing this item's parent (or, called on a parent
     * itself, its own variants) — e.g. "Red / Large" and "Blue / Small"
     * of the same base product, each its own full Item with its own SKU,
     * barcode, price and stock rather than a size/color pair stored on a
     * single row.
     */
    public function variants(): HasMany
    {
        return $this->hasMany(Item::class, 'parent_item_id');
    }

    public function isVariant(): bool
    {
        return $this->parent_item_id !== null;
    }

    public function totalStock(): float
    {
        return (float) $this->stocks()->sum('quantity');
    }

    /** The account a bill line for this item is pre-filled with (see the bill form); null = the default operating expenses. */
    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    public function itemUnits(): HasMany
    {
        return $this->hasMany(ItemUnit::class);
    }

    /**
     * How many of the item's base unit one unit of $unitId equals, e.g.
     * base unit "Ton", alt unit "Bag" with conversion_factor 40 means
     * factorFor(bagId) === 40.0 (1 Bag = 1/40 Ton). Null or the base unit
     * itself always returns 1 — no conversion needed.
     */
    public function conversionFactorFor(?int $unitId): float
    {
        if (! $unitId || $unitId === $this->base_unit_id) {
            return 1.0;
        }

        $itemUnit = $this->relationLoaded('itemUnits')
            ? $this->itemUnits->firstWhere('unit_id', $unitId)
            : $this->itemUnits()->where('unit_id', $unitId)->first();

        return $itemUnit ? (float) $itemUnit->conversion_factor : 1.0;
    }

    /**
     * The per-unit sale/purchase price for $unitId: the item unit's own
     * price override if one is set, otherwise derived from the base
     * unit_price divided by the conversion factor.
     */
    public function priceForUnit(?int $unitId): float
    {
        if (! $unitId || $unitId === $this->base_unit_id) {
            return (float) $this->unit_price;
        }

        $itemUnit = $this->relationLoaded('itemUnits')
            ? $this->itemUnits->firstWhere('unit_id', $unitId)
            : $this->itemUnits()->where('unit_id', $unitId)->first();

        if ($itemUnit && $itemUnit->unit_price !== null) {
            return (float) $itemUnit->unit_price;
        }

        $factor = $itemUnit ? (float) $itemUnit->conversion_factor : 1.0;

        return $factor > 0 ? (float) $this->unit_price / $factor : (float) $this->unit_price;
    }

    /**
     * The purchase-side counterpart to priceForUnit() — Bill/Purchase
     * Order line pre-fill must default to what this item COSTS
     * (purchase_price), never what it SELLS for (unit_price). Reused the
     * same conversion-factor math, but deliberately ignores item_units'
     * own unit_price column, which is a per-alt-unit SALE price override
     * and has no purchase-side equivalent in the schema. Returns 0 (not a
     * silent fallback to the sale price) when no purchase price has been
     * set, so the gap is obvious on the purchase document instead of
     * quietly defaulting to the wrong number.
     */
    public function purchasePriceForUnit(?int $unitId): float
    {
        $purchasePrice = (float) ($this->purchase_price ?? 0);

        if (! $unitId || $unitId === $this->base_unit_id) {
            return $purchasePrice;
        }

        $itemUnit = $this->relationLoaded('itemUnits')
            ? $this->itemUnits->firstWhere('unit_id', $unitId)
            : $this->itemUnits()->where('unit_id', $unitId)->first();

        $factor = $itemUnit ? (float) $itemUnit->conversion_factor : 1.0;

        return $factor > 0 ? $purchasePrice / $factor : $purchasePrice;
    }

    /**
     * Converts a line quantity sold/bought in $unitId into the item's base
     * unit quantity, for stock tracking (which is always kept in the base
     * unit regardless of what unit a given line was transacted in).
     */
    public function baseQuantityFor(float $quantity, ?int $unitId): float
    {
        $factor = $this->conversionFactorFor($unitId);

        return $factor > 0 ? $quantity / $factor : $quantity;
    }

    /**
     * Categories are free text, so "Spare parts" and "spare part " would
     * otherwise become separate groups. A new value is trimmed and, when it
     * matches an existing category ignoring case, takes that spelling.
     */
    public static function canonicalCategory(?string $category): ?string
    {
        $category = trim((string) $category);
        if ($category === '') {
            return null;
        }

        return static::query()->whereNotNull('category')
            ->whereRaw('LOWER(category) = ?', [mb_strtolower($category)])
            ->value('category') ?? $category;
    }

    /** @return \Illuminate\Support\Collection<int,string> */
    public static function categoryNames(): \Illuminate\Support\Collection
    {
        return static::query()->whereNotNull('category')->where('category', '!=', '')
            ->distinct()->orderBy('category')->pluck('category');
    }
}
