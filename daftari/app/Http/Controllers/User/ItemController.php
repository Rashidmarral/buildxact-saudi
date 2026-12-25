<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\ResolvesPerPage;
use App\Http\Controllers\User\Concerns\ExportsCsv;
use App\Http\Controllers\User\Concerns\ImportsCsv;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BillItem;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\ItemKitComponent;
use App\Models\ItemUnit;
use App\Models\PurchaseOrderItem;
use App\Models\QuotationItem;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Services\Limits\UsageLimitService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ItemController extends Controller
{
    use ExportsCsv, ImportsCsv, ResolvesPerPage;

    public function index(Request $request)
    {
        $query = Item::orderBy('name');

        \App\Support\ListSearch::apply($query, $request->query('search'), ['name','name_ar','sku','barcode','description','category']);
        \App\Models\Tag::filter($query, $request->query('tag'), 'item');

        $category = trim((string) $request->query('category', ''));
        if ($category === '__none') {
            $query->where(fn ($q) => $q->whereNull('category')->orWhere('category', ''));
        } elseif ($category !== '') {
            $query->whereRaw('LOWER(category) = ?', [mb_strtolower($category)]);
        }

        if ($request->query('export') === 'csv') {
            return $this->csvResponse('items.csv', $this->csvHeader(), $query->get()->map(fn ($item) => $this->csvRow($item)));
        }

        $items = $query->paginate($this->resolvePerPage($request))->withQueryString();

        $categories = Item::categoryNames();

        return view('user.items.index', compact('items', 'categories'));
    }

    /**
     * Audit finding MEDIUM-15: no list page could act on more than one
     * record at a time. Exports exactly the checked rows, independent of
     * the current filter.
     */
    /**
     * Printable sheet of barcode labels for the selected items. Posted from
     * the items list (ids[]) and re-posted by the sheet's own settings bar
     * (copies, columns, what to show). An item prints its barcode, else its
     * SKU; items with neither are listed as skipped rather than silently
     * dropped. Capped so a runaway copies value can't build a huge page.
     */
    public function labels(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $opts = $request->validate([
            'copies' => ['nullable', 'integer', 'min:1', 'max:100'],
            'columns' => ['nullable', 'integer', 'min:1', 'max:6'],
            'show_name' => ['nullable', 'boolean'],
            'show_price' => ['nullable', 'boolean'],
        ]);
        $settings = [
            'copies' => (int) ($opts['copies'] ?? 1),
            'columns' => (int) ($opts['columns'] ?? 3),
            'show_name' => $request->has('copies') ? $request->boolean('show_name') : true,
            'show_price' => $request->boolean('show_price'),
        ];

        $labels = collect();
        $skipped = collect();
        foreach (Item::whereIn('id', $ids)->orderBy('name')->get() as $item) {
            $code = trim((string) ($item->barcode ?: $item->sku));
            if (! \App\Support\Code128Svg::canEncode($code)) {
                $skipped->push($item);

                continue;
            }
            $labels->push(['item' => $item, 'code' => $code]);
        }

        if ($labels->count() * $settings['copies'] > 1000) {
            return back()->with('error', __('That would print more than 1,000 labels. Select fewer items or fewer copies.'));
        }

        return view('user.items.labels', ['labels' => $labels, 'skipped' => $skipped, 'ids' => $ids, 'settings' => $settings]);
    }

    public function bulkExport(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $items = Item::whereIn('id', $ids)->orderBy('name')->get();

        return $this->csvResponse('items-selected.csv', $this->csvHeader(), $items->map(fn ($item) => $this->csvRow($item)));
    }

    /**
     * Unlike the single-row destroy() below (which deletes unconditionally,
     * with no check at all), bulk delete adds the guard that was missing:
     * an item already used on an invoice, quotation, bill, or purchase
     * order line is kept rather than orphaning that line's item reference.
     */
    public function bulkDestroy(Request $request)
    {
        $ids = $this->validatedBulkIds($request);
        $items = Item::whereIn('id', $ids)->get();

        $deleted = 0;

        foreach ($items as $item) {
            $isUsed = InvoiceItem::where('item_id', $item->id)->exists()
                || QuotationItem::where('item_id', $item->id)->exists()
                || BillItem::where('item_id', $item->id)->exists()
                || PurchaseOrderItem::where('item_id', $item->id)->exists();

            if ($isUsed) {
                continue;
            }

            if ($item->image_path) {
                Storage::disk('public')->delete($item->image_path);
            }

            $item->delete();
            $deleted++;
        }

        $skipped = $items->count() - $deleted;

        return back()->with('status', $skipped > 0
            ? __(':deleted deleted, :skipped skipped — items already used on a document cannot be bulk deleted.', ['deleted' => $deleted, 'skipped' => $skipped])
            : __(':deleted item(s) deleted.', ['deleted' => $deleted]));
    }

    private const PRICE_FIELDS = ['unit_price', 'purchase_price'];

    /** Price fields this user may change — cost is off limits when cost visibility is restricted. */
    private function priceFields(): array
    {
        return Auth::user()->canViewCosts() ? self::PRICE_FIELDS : ['unit_price'];
    }

    private const PRICE_MODES = ['increase_percent', 'decrease_percent', 'add_amount', 'subtract_amount', 'set_to'];

    /**
     * Bulk price update in three steps on one route: the selection arrives as
     * `form` (pick the rule), `preview` shows old → new for every item, and
     * `apply` writes it. Nothing is saved before the apply step.
     */
    public function bulkPrice(Request $request)
    {
        $ids = array_slice($this->validatedBulkIds($request), 0, 500);
        $stage = $request->input('stage', 'form');
        $items = Item::whereIn('id', $ids)->orderBy('name')->get();

        if ($stage === 'form') {
            return view('user.items.bulk-price', ['items' => $items, 'ids' => $ids, 'rule' => null, 'rows' => null]);
        }

        $rule = $request->validate([
            'field' => ['required', Rule::in($this->priceFields())],
            'mode' => ['required', Rule::in(self::PRICE_MODES)],
            'value' => ['required', 'numeric', 'min:0', 'max:999999'],
            'rounding' => ['required', Rule::in(['none', 'half', 'whole'])],
        ]);

        if ($rule['mode'] === 'decrease_percent' && (float) $rule['value'] > 100) {
            return back()->withErrors(['value' => __('A decrease cannot be more than 100%.')])->withInput();
        }

        $rows = $items->map(function (Item $item) use ($rule) {
            $old = $item->{$rule['field']} === null ? null : (float) $item->{$rule['field']};
            $new = $this->newPrice($old, $rule);

            return ['item' => $item, 'old' => $old, 'new' => $new, 'skip' => $new === null || ($old !== null && abs($new - $old) < 0.005)];
        });

        if ($stage === 'preview') {
            return view('user.items.bulk-price', ['items' => $items, 'ids' => $ids, 'rule' => $rule, 'rows' => $rows]);
        }

        $changed = 0;
        \DB::transaction(function () use ($rows, $rule, &$changed) {
            foreach ($rows as $row) {
                if ($row['skip']) {
                    continue;
                }
                $row['item']->update([$rule['field'] => $row['new']]);
                $changed++;
            }
        });

        AuditLog::record('items.bulk_price', null, __('Bulk price update on :n item(s): :field :mode :value', ['n' => $changed, 'field' => $rule['field'], 'mode' => $rule['mode'], 'value' => $rule['value']]));

        return redirect()->route('app.items.index')->with('status', __(':n item price(s) updated.', ['n' => $changed]));
    }

    private function newPrice(?float $old, array $rule): ?float
    {
        $value = (float) $rule['value'];
        $new = match ($rule['mode']) {
            'set_to' => $value,
            'add_amount' => $old === null ? null : $old + $value,
            'subtract_amount' => $old === null ? null : $old - $value,
            'increase_percent' => $old === null ? null : $old * (1 + $value / 100),
            'decrease_percent' => $old === null ? null : $old * (1 - $value / 100),
        };

        if ($new === null) {
            return null;
        }

        $new = max(0.0, $new);

        return match ($rule['rounding']) {
            'half' => round($new * 2) / 2,
            'whole' => round($new),
            default => round($new, 2),
        };
    }

    /** Bulk edit of category, VAT rate, reorder point and active status (blank keeps each item's own value). */
    public function bulkEdit(Request $request)
    {
        $ids = array_slice($this->validatedBulkIds($request), 0, 500);
        $stage = $request->input('stage', 'form');
        $items = Item::whereIn('id', $ids)->orderBy('name')->get();
        $shared = ['items' => $items, 'ids' => $ids];

        if ($stage === 'form') {
            return view('user.items.bulk-edit', $shared + ['rule' => null, 'rows' => null]);
        }

        $rule = $request->validate([
            'category' => ['nullable', 'string', 'max:100'],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'reorder_point' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'is_active' => ['nullable', Rule::in(['1', '0'])],
        ]);
        $rule = array_filter($rule, fn ($v) => $v !== null && trim((string) $v) !== '');

        if ($rule === []) {
            return back()->withErrors(['category' => __('Fill in at least one field to change.')])->withInput();
        }

        if (isset($rule['category'])) {
            $rule['category'] = Item::canonicalCategory($rule['category']);
        }

        $rows = $items->map(function (Item $item) use ($rule) {
            $changes = [];
            foreach ($rule as $field => $new) {
                if ($field === 'reorder_point' && ! $item->track_inventory) {
                    continue;
                }
                $old = $item->{$field};
                $newValue = $field === 'is_active' ? (bool) (int) $new : $new;
                $oldComparable = $field === 'is_active' ? (bool) $old : $old;
                $same = in_array($field, ['vat_rate', 'reorder_point'], true)
                    ? ($old !== null && abs((float) $old - (float) $newValue) < 0.005)
                    : $oldComparable === $newValue;
                $changes[$field] = ['old' => $old, 'new' => $newValue, 'same' => $same];
            }

            return ['item' => $item, 'changes' => $changes, 'skip' => $changes === [] || collect($changes)->every(fn ($c) => $c['same'])];
        });

        if ($stage === 'preview') {
            return view('user.items.bulk-edit', $shared + ['rule' => $rule, 'rows' => $rows]);
        }

        $changed = 0;
        \DB::transaction(function () use ($rows, &$changed) {
            foreach ($rows as $row) {
                if ($row['skip']) {
                    continue;
                }
                $row['item']->update(collect($row['changes'])->map(fn ($c) => $c['new'])->all());
                $changed++;
            }
        });

        AuditLog::record('items.bulk_edit', null, __('Bulk edit on :n item(s): :fields', ['n' => $changed, 'fields' => collect($rule)->map(fn ($v, $k) => $k.' = '.$v)->implode(', ')]));

        return redirect()->route('app.items.index')->with('status', __(':n item(s) updated.', ['n' => $changed]));
    }

    private function validatedBulkIds(Request $request): array
    {
        return $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids'];
    }

    private function csvHeader(): array
    {
        return [__('Name'), __('SKU'), __('Type'), __('Unit price'), __('VAT rate'), __('Status')];
    }

    private function csvRow(Item $item): array
    {
        return [
            $item->name,
            $item->sku,
            $item->item_type === 'service' ? __('Service') : __('Physical'),
            number_format($item->unit_price, 2),
            $item->vat_rate,
            $item->is_active ? __('Active') : __('Inactive'),
        ];
    }

    public function create()
    {
        return view('user.items.form', [
            'item' => new Item,
            'units' => Unit::orderBy('name')->get(),
            'taxRates' => TaxRate::active()->effectiveAsOf()->orderByDesc('is_default')->orderBy('name')->get(),
            'customFieldDefinitions' => Item::customFieldDefinitions(),
            'customFieldValues' => [],
            'kitCandidates' => Item::where('is_kit', false)->orderBy('name')->get(),
            'expenseAccounts' => $this->expenseAccounts(),
        ]);
    }

    /** Active expense accounts for the "default expense account" choice, keeping the item's current one even if it was since deactivated. */
    private function expenseAccounts(?Item $item = null)
    {
        return Account::where('type', 'expense')
            ->where(fn ($q) => $q->where('is_active', true)->when($item?->expense_account_id, fn ($q2, $id) => $q2->orWhere('id', $id)))
            ->orderBy('code')->get();
    }

    public function store(Request $request)
    {
        if (app(UsageLimitService::class)->reached(Auth::user()->company, 'products')) {
            return back()->withErrors(['plan_limit' => app(UsageLimitService::class)->friendlyMessage(Auth::user()->company, 'products')])->withInput();
        }

        $data = $this->validated($request);
        $altUnits = $data['alt_units'] ?? [];
        $customFields = $data['custom_fields'] ?? [];
        $kitComponents = $data['kit_components'] ?? [];
        unset($data['alt_units'], $data['custom_fields'], $data['kit_components']);
        $data = $this->withImage($request, $data);

        $company = Auth::user()->company;
        if (empty($data['sku']) && $company->sku_auto_generate) {
            $data['sku'] = $this->generateSku($company);
        }

        $item = Item::create($data);
        $this->syncAltUnits($item, $altUnits);
        $item->syncCustomFieldValues($customFields);
        $this->syncKitComponents($item, $kitComponents);

        return redirect()->route('app.items.index')->with('status', __('Item saved.'));
    }

    public function edit(Item $item)
    {
        $item->load('customFieldValues', 'kitComponents', 'variants', 'parentItem');

        return view('user.items.form', [
            'item' => $item,
            'units' => Unit::orderBy('name')->get(),
            'taxRates' => TaxRate::active()->effectiveAsOf()->orderByDesc('is_default')->orderBy('name')->get(),
            'customFieldDefinitions' => Item::customFieldDefinitions(),
            'customFieldValues' => $item->customFieldValuesMap(),
            'kitCandidates' => Item::where('is_kit', false)->where('id', '!=', $item->id)->orderBy('name')->get(),
            'expenseAccounts' => $this->expenseAccounts($item),
        ]);
    }

    public function update(Request $request, Item $item)
    {
        $data = $this->validated($request, $item);
        $altUnits = $data['alt_units'] ?? [];
        $customFields = $data['custom_fields'] ?? [];
        $kitComponents = $data['kit_components'] ?? [];
        unset($data['alt_units'], $data['custom_fields'], $data['kit_components']);
        $data = $this->withImage($request, $data, $item);

        $before = ['name' => $item->name, 'name_ar' => $item->name_ar, 'description' => $item->description];

        $item->update($data);
        $this->syncAltUnits($item, $altUnits);
        $item->syncCustomFieldValues($customFields);
        $this->syncKitComponents($item, $kitComponents);
        $this->resyncDraftDocumentLines($item, $before);

        return redirect()->route('app.items.index')->with('status', __('Item updated.'));
    }

    /**
     * "if i update name or description of an item it should be
     * implemented or updated in quotation or invoice" — but only on a
     * document still being drafted. A quotation already sent to the
     * client, or an invoice already issued/submitted to ZATCA, keeps its
     * line text exactly as it was at the time (see the
     * 2026_09_07_002320 migration's own comment): the snapshot columns
     * exist specifically so a later rename never retroactively rewrites
     * a document someone has already seen, the same way a posted ledger
     * entry is never silently edited after the fact.
     */
    private function resyncDraftDocumentLines(Item $item, array $before): void
    {
        if ($before['name'] === $item->name && $before['name_ar'] === $item->name_ar && $before['description'] === $item->description) {
            return;
        }

        $fresh = ['description' => $item->name, 'name_ar' => $item->name_ar, 'item_description' => $item->description];

        InvoiceItem::where('item_id', $item->id)
            ->whereHas('invoice', fn ($q) => $q->where('status', 'draft')
                ->whereDoesntHave('zatcaInvoiceLogs', fn ($q2) => $q2->whereIn('status', ['cleared', 'reported'])))
            ->update($fresh);

        QuotationItem::where('item_id', $item->id)
            ->whereHas('quotation', fn ($q) => $q->where('status', 'draft'))
            ->update($fresh);
    }

    private function syncAltUnits(Item $item, array $altUnits): void
    {
        $item->itemUnits()->delete();

        foreach ($altUnits as $row) {
            if (empty($row['unit_id']) || (int) $row['unit_id'] === $item->base_unit_id) {
                continue;
            }

            ItemUnit::create([
                'item_id' => $item->id,
                'unit_id' => $row['unit_id'],
                'conversion_factor' => $row['conversion_factor'] ?? 1,
                'unit_price' => ($row['unit_price'] ?? '') !== '' ? $row['unit_price'] : null,
            ]);
        }
    }

    private function syncKitComponents(Item $item, array $components): void
    {
        $item->kitComponents()->delete();

        if (! $item->is_kit) {
            return;
        }

        foreach ($components as $row) {
            if (empty($row['component_item_id']) || empty($row['quantity']) || (int) $row['component_item_id'] === $item->id) {
                continue;
            }

            ItemKitComponent::create([
                'kit_item_id' => $item->id,
                'component_item_id' => $row['component_item_id'],
                'quantity' => $row['quantity'],
            ]);
        }
    }

    /**
     * A lightweight take on item variants: each variant is its own full
     * Item (own SKU, barcode, price, stock) rather than an attribute pair
     * stored on a single row — this just clones the shared fields from the
     * parent so the user isn't starting from a blank form for every size/
     * color combination, and links it back via parent_item_id so
     * Item::variants() can group them for display/reporting.
     */
    public function storeVariant(Request $request, Item $item)
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'variant_label' => ['required', 'string', 'max:100'],
            'sku' => ['nullable', 'string', 'max:40', Rule::unique('items', 'sku')->where('company_id', $companyId)],
            'barcode' => ['nullable', 'string', 'max:64'],
        ]);

        $variant = Item::create([
            'name' => trim($item->name.' — '.$data['variant_label']),
            'name_ar' => $item->name_ar ? trim($item->name_ar.' — '.$data['variant_label']) : null,
            'sku' => $data['sku'] ?? null,
            'barcode' => $data['barcode'] ?? null,
            'category' => $item->category,
            'item_type' => $item->item_type,
            'unit' => $item->unit,
            'unit_code' => $item->unit_code,
            'base_unit_id' => $item->base_unit_id,
            'unit_price' => $item->unit_price,
            'purchase_price' => $item->purchase_price,
            'vat_rate' => $item->vat_rate,
            'is_active' => true,
            'track_inventory' => $item->track_inventory,
            'tracking_type' => $item->tracking_type,
            'parent_item_id' => $item->parent_item_id ?? $item->id,
            'variant_label' => $data['variant_label'],
        ]);

        AuditLog::record('item.create_variant', $variant, __('Created variant :label of :item', ['label' => $data['variant_label'], 'item' => $item->name]));

        return redirect()->route('app.items.edit', $variant)->with('status', __('Variant created.'));
    }

    public function destroy(Item $item)
    {
        if ($item->image_path) {
            Storage::disk('public')->delete($item->image_path);
        }

        $item->delete();

        return redirect()->route('app.items.index')->with('status', __('Item deleted.'));
    }

    public function showImport()
    {
        return view('user.items.import');
    }

    public function importTemplate()
    {
        $csv = "name,item_type,sku,barcode,category,unit_price,purchase_price,vat_rate\n"
            .'"Portland Cement 50kg",physical,CEM-50,,Building Materials,25.00,18.00,15'."\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="items-template.csv"',
        ]);
    }

    private function importColumns(): array
    {
        return [
            ['key' => 'name', 'label' => __('Name'), 'required' => true],
            ['key' => 'item_type', 'label' => __('Type (service/physical)'), 'required' => false],
            ['key' => 'sku', 'label' => __('SKU'), 'required' => false],
            ['key' => 'barcode', 'label' => __('Barcode'), 'required' => false],
            ['key' => 'category', 'label' => __('Category'), 'required' => false],
            ['key' => 'unit_price', 'label' => __('Sale price'), 'required' => true],
            ['key' => 'purchase_price', 'label' => __('Purchase price'), 'required' => false],
            ['key' => 'vat_rate', 'label' => __('VAT rate (%)'), 'required' => false],
        ];
    }

    public function import(Request $request)
    {
        $rows = $this->resolveImportRows($request, $this->importColumns(), route('app.items.import.store'), route('app.items.import'), __('Import items'));

        if (! is_array($rows)) {
            return $rows;
        }

        $company = Auth::user()->company;
        $companyId = $company->id;

        // Security audit finding M-05: Client/Supplier import already cap
        // rows to the plan's remaining quota via $maxRows below; Item
        // import created every valid row unconditionally, bypassing the
        // max_items plan limit entirely.
        $limitService = app(UsageLimitService::class);
        $itemLimit = $limitService->limit($company, 'products');
        $maxRows = $itemLimit !== null ? max(0, $itemLimit - $limitService->usage($company, 'products')) : null;

        $canSeeCost = Auth::user()->canViewCosts();

        $result = $this->runRowImport(
            $rows,
            function (array $row) use ($companyId, $canSeeCost) {
                return Validator::make([
                    'name' => $row['name'] ?: null,
                    'item_type' => strtolower($row['item_type'] ?? '') === 'service' ? 'service' : 'physical',
                    'sku' => $row['sku'] ?: null,
                    'barcode' => $row['barcode'] ?: null,
                    'category' => Item::canonicalCategory($row['category'] ?: null),
                    'unit_price' => $row['unit_price'] ?: null,
                    'purchase_price' => $canSeeCost ? ($row['purchase_price'] ?: null) : null,
                    'vat_rate' => $row['vat_rate'] !== '' ? $row['vat_rate'] : TaxRate::defaultRate($companyId),
                ], [
                    'name' => ['required', 'string', 'max:255'],
                    'item_type' => ['required', 'in:service,physical'],
                    // Security audit finding M-19: also closes the same
                    // gap for CSV-imported rows — each row is created
                    // immediately (not batched), so this naturally also
                    // catches a duplicate SKU between two rows of the same
                    // file, not just against pre-existing items.
                    'sku' => ['nullable', 'string', 'max:40', Rule::unique('items', 'sku')->where('company_id', $companyId)],
                    'barcode' => ['nullable', 'string', 'max:64'],
                    'category' => ['nullable', 'string', 'max:100'],
                    'unit_price' => ['required', 'numeric', 'min:0'],
                    'purchase_price' => ['nullable', 'numeric', 'min:0'],
                    'vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
                ])->validate();
            },
            function (array $data) use ($companyId) {
                Item::create($data + [
                    'company_id' => $companyId,
                    'unit' => 'unit',
                    'unit_code' => 'PCE',
                    'base_unit_id' => Unit::where('company_id', $companyId)->where('code', 'PCE')->value('id'),
                    'is_active' => true,
                    'track_inventory' => false,
                ]);
            },
            $maxRows
        );

        AuditLog::record('item.import', null, __(':count item(s) imported via CSV', ['count' => $result['imported']]));

        return redirect()->route('app.items.import')->with('import_result', $result);
    }

    public function generateBarcode()
    {
        $length = Auth::user()->company->barcode_length ?: 12;
        $min = (int) str_pad('1', $length, '0');
        $max = (int) str_pad('', $length, '9');

        do {
            $barcode = (string) random_int($min, $max);
        } while (Item::where('barcode', $barcode)->exists());

        return response()->json(['barcode' => $barcode]);
    }

    /**
     * Collision retry mirrors generateBarcode() above — sku_next_number
     * is a clean running sequence, but a manually typed SKU on an
     * earlier item could already occupy a value this would otherwise
     * hand out.
     */
    private function generateSku(\App\Models\Company $company): string
    {
        do {
            $sku = ($company->sku_prefix ?: '').str_pad((string) $company->nextSkuNumber(), 5, '0', STR_PAD_LEFT);
        } while (Item::where('sku', $sku)->exists());

        return $sku;
    }

    private function withImage(Request $request, array $data, ?Item $item = null): array
    {
        if ($request->hasFile('image')) {
            if ($item?->image_path) {
                Storage::disk('public')->delete($item->image_path);
            }

            $data['image_path'] = $request->file('image')->store('items', 'public');
        }

        return $data;
    }

    private function validated(Request $request, ?Item $item = null): array
    {
        $companyId = Auth::user()->company_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'name_ar' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            // Security audit finding M-19: SKU had no uniqueness constraint
            // at all, not even per company — two items could silently share
            // one, breaking barcode/SKU lookups and CSV re-imports.
            'sku' => ['nullable', 'string', 'max:40', Rule::unique('items', 'sku')->where('company_id', $companyId)->ignore($item?->id)],
            'barcode' => ['nullable', 'string', 'max:64'],
            'category' => ['nullable', 'string', 'max:100'],
            'compatibility_notes' => ['nullable', 'string', 'max:2000'],
            'expiry_date' => ['nullable', 'date'],
            'item_type' => ['required', 'in:service,physical'],
            'base_unit_id' => ['nullable', Rule::exists('units', 'id')->where('company_id', $companyId)],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'expense_account_id' => ['nullable', Rule::exists('accounts', 'id')->where('company_id', $companyId)->where('type', 'expense')->where('is_active', true)],
            'vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'reorder_point' => ['nullable', 'numeric', 'min:0'],
            'tracking_type' => ['nullable', 'in:none,lot,serial'],
            'image' => ['nullable', 'image', 'max:2048'],
            'alt_units' => ['nullable', 'array'],
            'alt_units.*.unit_id' => ['nullable', Rule::exists('units', 'id')->where('company_id', $companyId)],
            'alt_units.*.conversion_factor' => ['nullable', 'numeric', 'min:0.0001'],
            'alt_units.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'custom_fields' => ['nullable', 'array'],
            'custom_fields.*' => ['nullable', 'string', 'max:2000'],
            'is_kit' => ['nullable', 'boolean'],
            'kit_components' => ['nullable', 'array'],
            'kit_components.*.component_item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'kit_components.*.quantity' => ['nullable', 'numeric', 'min:0.01'],
            'parent_item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'variant_label' => ['nullable', 'string', 'max:100'],
        ]);

        unset($data['image']);

        // Without cost access the purchase price is neither shown nor writable;
        // an edit keeps the stored value because the key is simply absent.
        if (! Auth::user()->canViewCosts()) {
            unset($data['purchase_price']);
        }

        $data['category'] = Item::canonicalCategory($data['category'] ?? null);

        $data['is_active'] = $request->boolean('is_active', true);
        $data['is_kit'] = $request->boolean('is_kit');
        $data['track_inventory'] = ! $data['is_kit'] && $data['item_type'] === 'physical' && $request->boolean('track_inventory');
        $data['tracking_type'] = $data['track_inventory'] ? ($data['tracking_type'] ?? 'none') : 'none';

        // Hidden while the company setting is off: the key is dropped so an edit keeps what is stored.
        if (! Auth::user()->company->item_expense_accounts_enabled) {
            unset($data['expense_account_id']);
        }

        // A stocked item is bought into Inventory, not expensed, so a default expense account would never apply.
        if ($data['track_inventory'] || $data['is_kit']) {
            $data['expense_account_id'] = null;
        }

        $baseUnit = ! empty($data['base_unit_id']) ? Unit::find($data['base_unit_id']) : null;

        // The form's "None (defaults to Piece / PCE)" option only holds
        // that promise if something here actually assigns Piece — left
        // as null, the item never gets a base_unit_id, and the unit
        // picker on invoice/quotation/bill/PO forms stays permanently
        // disabled for it (it only enables once the selected item has at
        // least one unit).
        if (! $baseUnit) {
            $baseUnit = Unit::where('company_id', $companyId)->where('code', 'PCE')->first();
            $data['base_unit_id'] = $baseUnit?->id;
        }

        $data['unit'] = $baseUnit->name ?? 'unit';
        $data['unit_code'] = $baseUnit ? ($baseUnit->code ?: 'PCE') : 'PCE';

        $this->validateRequiredCustomFields(Item::customFieldDefinitions(), $data['custom_fields'] ?? []);

        return $data;
    }

    private function validateRequiredCustomFields($definitions, array $submitted): void
    {
        $errors = [];
        foreach ($definitions as $definition) {
            if (! $definition->is_required) {
                continue;
            }
            $value = $submitted[$definition->id] ?? null;
            if ($value === null || $value === '') {
                $errors["custom_fields.{$definition->id}"] = __(':field is required.', ['field' => $definition->label]);
            }
        }

        if ($errors) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }
}
