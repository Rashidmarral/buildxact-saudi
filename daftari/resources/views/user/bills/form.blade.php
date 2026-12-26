@extends('layouts.app')

@section('title', __('New Bill'))

@section('content')
@php
$company = auth()->user()->company;
@endphp

<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Create Bill') }}</h1>
    <div class="flex items-center gap-3">
        <button type="button" id="preview-btn" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Preview Bill') }}</button>
        <a href="{{ route('app.bills.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Cancel') }}</a>
        <div class="relative">
            <div class="flex">
                <button type="submit" form="bill-form" name="post_immediately" value="0" class="rounded-s-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save as draft') }}</button>
                <button type="button" id="save-menu-toggle" class="rounded-e-lg border-s border-brand-800 bg-brand-700 px-2 text-white hover:bg-brand-800">▾</button>
            </div>
            <div id="save-menu" class="hidden absolute end-0 mt-1 w-48 rounded-lg border border-slate-200 bg-white shadow-lg z-10">
                <button type="submit" form="bill-form" name="post_immediately" value="1" class="block w-full text-start px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">{{ __('Save & post') }}</button>
            </div>
        </div>
    </div>
</div>

<form method="POST" action="{{ route('app.bills.store') }}" id="bill-form" class="space-y-6">
    @csrf

    <div class="bg-white rounded-xl border border-slate-100 p-6 flex items-center justify-between gap-6">
        <div class="flex items-center gap-3">
            @if ($company->logo_path)
                <img src="{{ Storage::url($company->logo_path) }}" alt="{{ $company->name }}" class="h-12 w-12 rounded-lg object-cover border border-slate-100">
            @else
                <a href="{{ route('app.settings.index') }}" class="h-12 w-12 shrink-0 rounded-lg border border-dashed border-slate-200 flex items-center justify-center text-slate-300 text-xs text-center hover:border-brand-300">{{ __('+ Logo') }}</a>
            @endif
            <div>
                <p class="font-semibold text-slate-900">{{ $company->name }}</p>
                @if ($company->vat_number)<p class="text-xs text-slate-400">{{ __('Tax ID') }}: {{ $company->vat_number }}</p>@endif
            </div>
        </div>
        <div class="text-end">
            <p class="text-xs font-semibold uppercase text-slate-400">{{ __('Bill number') }}</p>
            <p class="font-semibold text-slate-800">{{ $nextNumberPreview }}</p>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <h2 class="font-semibold text-slate-900 mb-4 flex items-center gap-2">
            <span class="inline-flex h-6 w-6 items-center justify-center rounded-md bg-brand-50 text-brand-600">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path d="M4 4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4Zm3 2a1 1 0 0 0 0 2h6a1 1 0 1 0 0-2H7Zm0 4a1 1 0 0 0 0 2h6a1 1 0 1 0 0-2H7Zm0 4a1 1 0 1 0 0 2h3a1 1 0 1 0 0-2H7Z"/></svg>
            </span>
            {{ __('Bill details') }}
        </h2>
        <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-5">
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Supplier') }}</label>
            <select name="supplier_id" id="pv-supplier" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('Select a supplier') }}</option>
                @foreach ($suppliers as $supplier)
                    <option value="{{ $supplier->id }}" data-resident="{{ $supplier->is_resident ? '1' : '0' }}" data-terms-days="{{ $supplier->payment_terms_days }}" @selected(old('supplier_id') == $supplier->id)>{{ $supplier->display_name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Supplier reference (optional)') }}</label>
            <input type="text" name="supplier_reference" value="{{ old('supplier_reference') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            @if (session('duplicate_bill'))
                <label class="mt-2 flex items-center gap-2 text-sm text-amber-700"><input type="checkbox" name="confirm_duplicate" value="1" class="rounded border-slate-300"> {{ __('Save anyway — this is a different invoice') }}</label>
            @endif
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Bill date') }}</label>
            <input type="date" name="bill_date" id="pv-bill-date" value="{{ old('bill_date', optional($bill->bill_date)->format('Y-m-d')) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Due date') }}</label>
            <input type="date" name="due_date" id="pv-due-date" value="{{ old('due_date', optional($bill->due_date)->format('Y-m-d')) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        @if ($projects->isNotEmpty())
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Project (optional)') }}</label>
                <select name="project_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($projects as $project)
                        <option value="{{ $project->id }}" @selected(old('project_id', $bill->project_id) == $project->id)>{{ $project->code }} - {{ $project->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @php $__cc = \App\Support\CostCentreChoice::currentFor('bill', $bill->id); @endphp
        @include('user.partials.cost-centre-select', ['selected' => $__cc['id'], 'split' => $__cc['split']])
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Currency') }}</label>
            <select name="currency" id="currency" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                @foreach ($currencies as $code => $label)
                    <option value="{{ $code }}" data-base="{{ $code === $company->currency ? '1' : '0' }}" @selected(old('currency', $bill->currency ?? $company->currency) === $code)>{{ __($label) }}</option>
                @endforeach
            </select>
        </div>
        <div id="exchange-rate-wrap" class="{{ old('currency', $bill->currency ?? $company->currency) === $company->currency ? 'hidden' : '' }}">
            <label class="block text-sm font-medium text-slate-700">{{ __('Exchange rate (to :currency)', ['currency' => $company->currency]) }}</label>
            <input type="number" step="0.000001" min="0.000001" name="exchange_rate" id="exchange_rate" value="{{ old('exchange_rate', $bill->exchange_rate ?? 1) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            <p class="text-xs text-slate-400 mt-1">{{ __('Amounts below stay in the selected currency. Your ledger converts them to :currency using this rate.', ['currency' => $company->currency]) }}</p>
        </div>
        <div class="md:col-span-2">
            <label class="inline-flex items-start gap-2 text-sm text-slate-700">
                <input type="hidden" name="reverse_charge" value="0">
                <input type="checkbox" name="reverse_charge" value="1" class="mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500" @checked(old('reverse_charge'))>
                <span>
                    <span class="font-medium">{{ __('Reverse charge (services from a non-resident supplier)') }}</span>
                    <span class="block text-xs text-slate-400">{{ __('The supplier charges no Saudi VAT, so you account for 15% yourself: it is declared as output tax and claimed back as input tax on the same return.') }}</span>
                </span>
            </label>
        </div>
        @if ($whtRates->isNotEmpty())
            <div id="wht-rate-wrap" class="hidden">
                <label class="block text-sm font-medium text-slate-700">{{ __('Withholding tax category') }}</label>
                <select name="wht_rate_id" id="wht_rate_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($whtRates as $rate)
                        <option value="{{ $rate->id }}" @selected(old('wht_rate_id') == $rate->id)>{{ $rate->name }} ({{ number_format((float) $rate->rate, 2) }}%)</option>
                    @endforeach
                </select>
                <p class="text-xs text-slate-400 mt-1">{{ __('This supplier is marked non-resident — pick a category if this bill is subject to Saudi withholding tax.') }}</p>
            </div>
        @endif
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <h2 class="font-semibold text-slate-900 flex items-center gap-2">
                <span class="inline-flex h-6 w-6 items-center justify-center rounded-md bg-brand-50 text-brand-600">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M2 4.75A.75.75 0 0 1 2.75 4h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 4.75Zm0 5A.75.75 0 0 1 2.75 9h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 9.75Zm0 5a.75.75 0 0 1 .75-.75h7.5a.75.75 0 0 1 0 1.5h-7.5a.75.75 0 0 1-.75-.75Z" clip-rule="evenodd"/></svg>
                </span>
                {{ __('Line items') }}
            </h2>
            <div class="flex items-center gap-3">
                @if ($warehouses->isNotEmpty())
                    <select name="warehouse_id" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('No stock receipt') }}</option>
                        @foreach ($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}" @selected(old('warehouse_id', $bill->warehouse_id) == $warehouse->id)>{{ $warehouse->code }} — {{ $warehouse->name }}</option>
                        @endforeach
                    </select>
                @endif
                <button type="button" id="scan-line-barcode" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('Scan barcode') }}</button>
                <button type="button" id="add-row" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Add line') }}</button>
            </div>
        </div>
        <p class="text-xs text-slate-400 mb-3">{{ __('GL Account lets you post a line somewhere other than the default Operating Expenses account — e.g. pick Fixed Assets for a capital purchase. Tracked-inventory items always post to Inventory regardless of what\'s picked here.') }}</p>

        <div class="overflow-x-auto">
            <table class="w-full text-sm" id="items-table">
                <thead>
                    <tr class="text-left text-slate-500 border-b border-slate-100">
                        <th class="py-2 pe-3 font-medium w-1/4">{{ __('Item') }}</th>
                        <th class="py-2 pe-3 font-medium">{{ __('Description') }}</th>
                        <th class="py-2 pe-3 font-medium w-20">{{ __('Qty') }}</th>
                        <th class="py-2 pe-3 font-medium w-28">{{ __('Unit') }}</th>
                        <th class="py-2 pe-3 font-medium w-28">{{ __('Unit price') }}</th>
                        <th class="py-2 pe-3 font-medium w-24">{{ __('VAT %') }}</th>
                        <th class="py-2 pe-3 font-medium w-40">{{ __('GL Account') }}</th>
                        <th class="py-2 pe-3 font-medium w-28">{{ __('Line total') }}</th>
                        <th class="py-2 w-8"></th>
                    </tr>
                </thead>
                <tbody id="items-body"></tbody>
            </table>
        </div>

        <div class="mt-6 flex justify-end">
            <div class="w-full max-w-xs space-y-2 text-sm bg-slate-50 rounded-xl border border-slate-100 p-4">
                <div class="flex justify-between text-slate-500"><span>{{ __('Subtotal') }}</span><span id="summary-subtotal" class="font-medium text-slate-700">{{ \App\Support\Money::format(0) }}</span></div>
                <div class="flex justify-between items-center text-slate-500">
                    <span>{{ __('Discount') }}</span>
                    <div class="flex items-center gap-1">
                        <input type="number" step="0.01" min="0" name="discount_value" id="discount_value" value="{{ old('discount_value', 0) }}" class="w-20 rounded-lg border border-slate-200 bg-white text-end focus:border-brand-500 focus:ring-brand-500">
                        <select name="discount_type" id="discount_type" class="rounded-lg border border-slate-200 bg-white text-xs focus:border-brand-500 focus:ring-brand-500">
                            <option value="fixed" @selected(old('discount_type', 'fixed') === 'fixed')>{{ __('Fixed') }}</option>
                            <option value="percentage" @selected(old('discount_type') === 'percentage')>%</option>
                        </select>
                    </div>
                </div>
                <div class="flex justify-between text-slate-500"><span>{{ __('VAT') }}</span><span id="summary-vat" class="font-medium text-slate-700">{{ \App\Support\Money::format(0) }}</span></div>
                <div class="flex justify-between font-bold text-slate-900 text-base pt-2 border-t border-slate-200"><span>{{ __('Total') }}</span><span id="summary-total">{{ \App\Support\Money::format(0) }}</span></div>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <label class="block text-sm font-medium text-slate-700">{{ __('Notes') }}</label>
        @include('user.partials.text-snippet-picker')
        <textarea name="notes" id="pv-notes" rows="3" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes') }}</textarea>
    </div>

    <p class="text-xs text-slate-400">{{ __('Attachments can be added once the bill is saved.') }}</p>
</form>

@php
    $catalogJson = \Illuminate\Support\Js::from($items->map(function ($i) {
        return [
            'id' => $i->id,
            'name' => $i->display_name,
            'name_ar' => $i->name_ar,
            'sku' => $i->sku,
            'unit_price' => (float) ($i->purchase_price ?? 0),
            'vat_rate' => (float) $i->vat_rate,
            'barcode' => $i->barcode,
            'expense_account_id' => (auth()->user()->company->item_expense_accounts_enabled && ! $i->track_inventory) ? $i->expense_account_id : null,
            'units' => collect($i->baseUnit ? [['id' => $i->baseUnit->id, 'label' => $i->baseUnit->label(), 'price' => (float) ($i->purchase_price ?? 0)]] : [])
                ->merge($i->itemUnits->map(fn ($iu) => ['id' => $iu->unit_id, 'label' => $iu->unit?->label(), 'price' => (float) $i->purchasePriceForUnit($iu->unit_id)]))
                ->values(),
        ];
    })->values());
    $unitsJson = \Illuminate\Support\Js::from($units->map(fn ($u) => ['id' => $u->id, 'label' => $u->label()])->values());
    $glAccountsJson = \Illuminate\Support\Js::from($glAccounts->map(fn ($a) => ['id' => $a->id, 'label' => $a->code.' — '.$a->name])->values());
@endphp

<dialog id="preview-modal" class="rounded-2xl border border-slate-100 p-0 w-full max-w-2xl backdrop:bg-slate-900/40">
    <div class="p-6">
        <div class="flex items-start justify-between mb-4">
            <h3 class="text-lg font-bold text-slate-900">{{ __('Bill preview') }}</h3>
            <button type="button" onclick="document.getElementById('preview-modal').close()" class="text-slate-400 hover:text-slate-600">✕</button>
        </div>
        <div class="flex justify-between items-start">
            <div>
                <h2 class="text-xl font-bold text-slate-900">{{ $company->name }}</h2>
                @if ($company->vat_number)<p class="text-sm text-slate-500">{{ __('VAT') }}: {{ $company->vat_number }}</p>@endif
            </div>
            <div class="text-end text-sm text-slate-500">
                <p class="font-semibold text-slate-800">{{ $nextNumberPreview }}</p>
                <p id="preview-date"></p>
            </div>
        </div>
        <p class="mt-4 text-sm text-slate-500">{{ __('Vendor') }}: <span id="preview-supplier" class="font-medium text-slate-800"></span></p>
        <table class="w-full text-sm mt-4">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-200">
                    <th class="py-2">{{ __('Description') }}</th>
                    <th class="py-2 text-end">{{ __('Qty') }}</th>
                    <th class="py-2 text-end">{{ __('Unit price') }}</th>
                    <th class="py-2 text-end">{{ __('Total') }}</th>
                </tr>
            </thead>
            <tbody id="preview-items"></tbody>
        </table>
        <div class="mt-4 flex justify-end">
            <div class="w-full max-w-xs space-y-1 text-sm">
                <div class="flex justify-between text-slate-500"><span>{{ __('Subtotal') }}</span><span id="preview-subtotal"></span></div>
                <div class="flex justify-between text-slate-500"><span>{{ __('VAT') }}</span><span id="preview-vat"></span></div>
                <div class="flex justify-between font-bold text-slate-900 border-t border-slate-100 pt-1"><span>{{ __('Total') }}</span><span id="preview-total"></span></div>
            </div>
        </div>
        <p id="preview-notes" class="mt-4 text-sm text-slate-500"></p>
    </div>
</dialog>

<script>
const CATALOG = {!! $catalogJson !!};
const ALL_UNITS = {!! $unitsJson !!};
const GL_ACCOUNTS = {!! $glAccountsJson !!};
const tbody = document.getElementById('items-body');
let rowIndex = 0;

// A line's GL Account override only matters once it's not a
// tracked-inventory item — LedgerPostingService::postBillPosted() always
// capitalizes a stock item's cost to Inventory Asset regardless of what's
// picked here, same as the default Operating Expenses account it
// otherwise falls back to.
function glAccountOptionsHtml(selectedId) {
    return GL_ACCOUNTS.map(a => `<option value="${a.id}"${String(selectedId ?? '') === String(a.id) ? ' selected' : ''}>${escapeHtml(a.label)}</option>`).join('');
}

const CURRENCY_SYMBOL = '{{ \App\Support\Money::symbol() }}';
function fmt(n) {
    return CURRENCY_SYMBOL + ' ' + (Math.round(n * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

@include('user.partials.item-picker')
@include('user.partials.supplier-price-hint')

function addRow(data) {
    data = data || { item_id: '', description: '', quantity: 1, unit_price: 0, vat_rate: {{ \App\Models\TaxRate::defaultRate(auth()->user()->company_id) }}, account_id: '' };
    const i = rowIndex++;
    const tr = document.createElement('tr');
    tr.className = 'border-b border-slate-50 hover:bg-slate-50/70';
    tr.innerHTML = `
        <td class="py-2 pe-3">${itemCellHtml(i, data)}</td>
        <td class="py-2 pe-3"><input type="text" name="items[${i}][description]" data-role="description" value="${escapeHtml(data.description)}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0.01" name="items[${i}][quantity]" data-role="quantity" value="${data.quantity}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><select name="items[${i}][unit_id]" data-role="unit" disabled class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></select></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" name="items[${i}][unit_price]" data-role="unit_price" value="${data.unit_price}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" max="100" name="items[${i}][vat_rate]" data-role="vat_rate" value="${data.vat_rate}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3">
            <select name="items[${i}][account_id]" data-role="account_id" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                <option value="">${@json(__('Default (Operating Expenses)'))}</option>
                ${glAccountOptionsHtml(data.account_id)}
            </select>
        </td>
        <td class="py-2 pe-3 text-slate-700" data-role="line_total">${CURRENCY_SYMBOL} 0.00</td>
        <td class="py-2"><button type="button" data-role="remove" class="text-slate-400 hover:text-red-600">&times;</button></td>
    `;
    tbody.appendChild(tr);

    wireItemPicker(tr, data);

    populateUnitOptions(tr, data.item_id, data.unit_id);

    tr.querySelector('[data-role="unit"]').addEventListener('change', () => {
        const unitSelect = tr.querySelector('[data-role="unit"]');
        const opt = unitSelect.selectedOptions[0];
        if (opt && opt.dataset.price !== undefined) {
            tr.querySelector('[data-role="unit_price"]').value = opt.dataset.price;
        }
        recalc();
    });

    tr.querySelectorAll('input[type="number"]').forEach(el => el.addEventListener('input', recalc));
    tr.querySelector('[data-role="remove"]').addEventListener('click', () => { tr.remove(); recalc(); });

    recalc();
}

function populateUnitOptions(tr, itemId, selectedUnitId) {
    const unitSelect = tr.querySelector('[data-role="unit"]');
    const catalogItem = CATALOG.find(c => String(c.id) === String(itemId));

    if (catalogItem) {
        // The dropdown must always offer every unit the company has
        // configured (PCS, KG, HRS, ...), not just the handful this one
        // item happens to have a price override for — picking a catalog
        // item used to narrow the list down to its own units alone,
        // silently hiding the rest. A unit the item does have its own
        // price for (its base unit, or one from Item Units) still gets
        // that price auto-filled on selection; any other company unit is
        // still fully selectable, just with no price pre-filled.
        const priceByUnit = new Map(catalogItem.units.map(u => [String(u.id), u.price]));
        const options = ALL_UNITS.map(u => ({ id: u.id, label: u.label, price: priceByUnit.get(String(u.id)) }));

        if (! options.length) {
            unitSelect.innerHTML = '';
            unitSelect.disabled = true;
            return;
        }

        unitSelect.disabled = false;
        unitSelect.innerHTML = options.map(u => `<option value="${u.id}"${u.price !== undefined ? ` data-price="${u.price}"` : ''}>${u.label}</option>`).join('');
        // Defaults to the item's own base/first configured unit (not
        // just whichever unit happens to be first company-wide) when
        // this is a brand-new line with nothing already selected.
        unitSelect.value = selectedUnitId || catalogItem.units[0]?.id || options[0].id;
        return;
    }

    // Custom line (no linked catalog item): no per-item conversion or
    // price override exists, but the user can still pick any of the
    // company's units directly for display/ZATCA purposes.
    if (! ALL_UNITS.length) {
        unitSelect.innerHTML = '';
        unitSelect.disabled = true;
        return;
    }

    unitSelect.disabled = false;
    unitSelect.innerHTML = `<option value="">${@json(__('No unit'))}</option>` + ALL_UNITS.map(u => `<option value="${u.id}">${u.label}</option>`).join('');
    unitSelect.value = selectedUnitId || '';
}

function discountAmount(subtotal) {
    const value = parseFloat(document.getElementById('discount_value').value) || 0;
    return document.getElementById('discount_type').value === 'percentage' ? subtotal * value / 100 : value;
}

function recalc() {
    let subtotal = 0, vat = 0;
    tbody.querySelectorAll('tr').forEach(tr => {
        const q = parseFloat(tr.querySelector('[data-role="quantity"]').value) || 0;
        const p = parseFloat(tr.querySelector('[data-role="unit_price"]').value) || 0;
        const v = parseFloat(tr.querySelector('[data-role="vat_rate"]').value) || 0;
        const lineSub = q * p;
        const lineVat = lineSub * (v / 100);
        tr.querySelector('[data-role="line_total"]').textContent = fmt(lineSub + lineVat);
        subtotal += lineSub;
        vat += lineVat;
    });
    const discount = discountAmount(subtotal);
    document.getElementById('summary-subtotal').textContent = fmt(subtotal);
    document.getElementById('summary-vat').textContent = fmt(vat);
    document.getElementById('summary-total').textContent = fmt(subtotal - discount + vat);
}

document.getElementById('add-row').addEventListener('click', () => addRow());
document.getElementById('discount_value').addEventListener('input', recalc);
document.getElementById('discount_type').addEventListener('change', recalc);

document.getElementById('scan-line-barcode').addEventListener('click', () => {
    window.DaftariBarcodeScanner.open((code) => {
        const item = CATALOG.find(c => c.barcode && c.barcode === code);
        if (!item) {
            alert(@json(__('No item found with that barcode.')));
            return;
        }

        const existingRow = Array.from(tbody.querySelectorAll('tr')).find(
            tr => tr.querySelector('[data-role="item_id"]')?.value === String(item.id)
        );
        if (existingRow) {
            const qtyInput = existingRow.querySelector('[data-role="quantity"]');
            qtyInput.value = (parseFloat(qtyInput.value) || 0) + 1;
            recalc();
            return;
        }

        addRow({ item_id: item.id, description: item.name, quantity: 1, unit_price: item.unit_price, vat_rate: item.vat_rate, account_id: item.expense_account_id || '' });
    }, @json(__('Scan barcode')), @json(__('Point the camera at the item\'s barcode to add it as a line.')));
});

{{-- Lines copied from another bill (or kept after a validation error). --}}
const PREFILL_LINES = {!! \Illuminate\Support\Js::from(array_values((array) old('items', []))) !!};
if (PREFILL_LINES.length) {
    PREFILL_LINES.forEach(line => addRow(line));
} else {
    addRow();
}

document.getElementById('bill-form').addEventListener('submit', (e) => {
    if (!tbody.querySelector('tr')) {
        e.preventDefault();
        alert(@json(__('Add at least one line item.')));
    }
});

document.getElementById('save-menu-toggle').addEventListener('click', () => {
    document.getElementById('save-menu').classList.toggle('hidden');
});
document.addEventListener('click', (e) => {
    if (! e.target.closest('#save-menu-toggle') && ! e.target.closest('#save-menu')) {
        document.getElementById('save-menu').classList.add('hidden');
    }
});

document.getElementById('preview-btn').addEventListener('click', () => {
    const supplierSelect = document.getElementById('pv-supplier');
    document.getElementById('preview-supplier').textContent = supplierSelect.selectedOptions[0]?.text || '—';
    document.getElementById('preview-date').textContent = document.getElementById('pv-bill-date').value || '';
    document.getElementById('preview-notes').textContent = document.getElementById('pv-notes').value || '';

    let subtotal = 0, vat = 0;
    const rows = [];
    tbody.querySelectorAll('tr').forEach(tr => {
        const description = tr.querySelector('[data-role="description"]').value;
        const q = parseFloat(tr.querySelector('[data-role="quantity"]').value) || 0;
        const p = parseFloat(tr.querySelector('[data-role="unit_price"]').value) || 0;
        const v = parseFloat(tr.querySelector('[data-role="vat_rate"]').value) || 0;
        const lineSub = q * p;
        subtotal += lineSub;
        vat += lineSub * (v / 100);
        rows.push(`<tr class="border-b border-slate-50"><td class="py-2">${description}</td><td class="py-2 text-end">${q}</td><td class="py-2 text-end">${fmt(p)}</td><td class="py-2 text-end">${fmt(lineSub)}</td></tr>`);
    });
    document.getElementById('preview-items').innerHTML = rows.join('');
    document.getElementById('preview-subtotal').textContent = fmt(subtotal);
    document.getElementById('preview-vat').textContent = fmt(vat);
    document.getElementById('preview-total').textContent = fmt(subtotal + vat - discountAmount(subtotal));

    document.getElementById('preview-modal').showModal();
});

const STORED_RATES = @json(\App\Models\ExchangeRate::latestMap($company->id));
document.getElementById('currency').addEventListener('change', (e) => {
    const stored = STORED_RATES[e.target.value];
    if (stored && e.target.selectedOptions[0].dataset.base !== '1') {
        document.getElementById('exchange_rate').value = stored;
    }
    const isBase = e.target.selectedOptions[0].dataset.base === '1';
    document.getElementById('exchange-rate-wrap').classList.toggle('hidden', isBase);
    if (isBase) {
        document.getElementById('exchange_rate').value = 1;
    }
});

// A supplier's own payment terms fill the due date from the bill date, until
// the user types a due date themselves.
(() => {
    const supplier = document.getElementById('pv-supplier');
    const billDate = document.getElementById('pv-bill-date');
    const dueDate = document.getElementById('pv-due-date');
    if (!supplier || !billDate || !dueDate) return;
    let typedByUser = false;
    dueDate.addEventListener('input', () => { typedByUser = true; });
    const apply = () => {
        const days = supplier.selectedOptions[0] ? supplier.selectedOptions[0].dataset.termsDays : '';
        if (typedByUser || days === '' || days === undefined || !billDate.value) return;
        const d = new Date(billDate.value + 'T00:00:00');
        d.setDate(d.getDate() + parseInt(days, 10));
        dueDate.value = d.toISOString().slice(0, 10);
    };
    supplier.addEventListener('change', () => { typedByUser = false; apply(); });
    billDate.addEventListener('change', apply);
})();

const whtRateWrap = document.getElementById('wht-rate-wrap');
if (whtRateWrap) {
    const whtSupplierSelect = document.getElementById('pv-supplier');
    const toggleWht = () => {
        const option = whtSupplierSelect.selectedOptions[0];
        const isNonResident = option && option.dataset.resident === '0';
        whtRateWrap.classList.toggle('hidden', ! isNonResident);
        if (! isNonResident) {
            document.getElementById('wht_rate_id').value = '';
        }
    };
    whtSupplierSelect.addEventListener('change', toggleWht);
    toggleWht();
}
</script>
@endsection
