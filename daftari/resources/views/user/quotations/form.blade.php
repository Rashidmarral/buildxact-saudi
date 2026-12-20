@extends('layouts.app')

@section('title', $quotation->exists ? __('Edit Quotation') : ($quotation->type === 'proforma' ? __('New Proforma Invoice') : __('New Quotation')))

@section('content')
@php
$existingItems = $quotation->exists ? $quotation->items()->orderBy('sort_order')->get() : collect();
$company = auth()->user()->company;
$showLineDiscounts = $company->allowsLineDiscounts($quotation->exists ? $quotation : null);
@endphp

<div class="mb-6 flex flex-wrap items-center justify-between gap-4">
    <div class="flex flex-wrap items-center gap-3">
        <a href="{{ route('app.quotations.index') }}" title="{{ __('Back') }}" class="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-500 shadow-sm transition hover:border-slate-300 hover:text-slate-700">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5 rtl:rotate-180"><path fill-rule="evenodd" d="M17 10a.75.75 0 0 1-.75.75H5.612l4.158 3.96a.75.75 0 1 1-1.04 1.08l-5.5-5.25a.75.75 0 0 1 0-1.08l5.5-5.25a.75.75 0 1 1 1.04 1.08L5.612 9.25H16.25A.75.75 0 0 1 17 10Z" clip-rule="evenodd"/></svg>
        </a>
        <h1 class="text-2xl font-bold tracking-tight text-slate-900">
            @if ($quotation->exists)
                {{ $quotation->type === 'proforma' ? __('Edit proforma invoice') : __('Edit quotation') }}@if ($quotation->quotation_number) <span class="ms-1 rounded-lg bg-slate-100 px-2 py-0.5 align-middle text-sm font-semibold text-slate-600">{{ $quotation->quotation_number }}</span>@endif
            @else
                {{ __('Create') }}
            @endif
        </h1>
        @unless ($quotation->exists)
            <div class="flex items-center gap-1 rounded-xl bg-slate-100 p-1 text-sm">
                <button type="button" data-type-tab="quotation" class="type-tab rounded-lg px-3 py-1.5 font-semibold transition {{ $quotation->type !== 'proforma' ? 'bg-slate-900 text-white' : 'text-slate-500' }}">{{ __('Quotation') }}</button>
                <button type="button" data-type-tab="proforma" class="type-tab rounded-lg px-3 py-1.5 font-semibold transition {{ $quotation->type === 'proforma' ? 'bg-slate-900 text-white' : 'text-slate-500' }}">{{ __('Proforma Invoice') }}</button>
            </div>
        @endunless
    </div>
    <div class="flex items-center gap-2">
        <button type="button" id="preview-btn" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M10 12.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z"/><path fill-rule="evenodd" d="M.664 10.59a1.651 1.651 0 0 1 0-1.186A10.004 10.004 0 0 1 10 3c4.257 0 7.893 2.66 9.336 6.41.147.381.146.804 0 1.186A10.004 10.004 0 0 1 10 17c-4.257 0-7.893-2.66-9.336-6.41ZM14 10a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" clip-rule="evenodd"/></svg>
            {{ __('Preview') }}
        </button>
        <div class="relative">
            <div class="flex shadow-sm">
                <button type="submit" form="quotation-form" name="send_immediately" value="0" class="rounded-s-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save as draft') }}</button>
                <button type="button" id="save-menu-toggle" class="rounded-e-lg border-s border-brand-700 bg-brand-600 px-2.5 text-white hover:bg-brand-700">▾</button>
            </div>
            <div id="save-menu" class="absolute end-0 z-20 mt-1 hidden w-48 rounded-xl border border-slate-200 bg-white p-1 shadow-lg">
                <button type="submit" form="quotation-form" name="send_immediately" value="1" class="block w-full rounded-lg px-4 py-2 text-start text-sm text-slate-700 hover:bg-slate-50">{{ __('Save & issue') }}</button>
            </div>
        </div>
    </div>
</div>

<form method="POST" action="{{ $quotation->exists ? route('app.quotations.update', $quotation) : route('app.quotations.store') }}" id="quotation-form" class="space-y-6">
    @csrf
    @if ($quotation->exists) @method('PUT') @endif
    <input type="hidden" name="type" id="type-input" value="{{ $quotation->type }}">

    <div class="bg-white rounded-2xl border border-slate-200/70 shadow-sm p-6 flex items-start justify-between gap-6">
        <div class="space-y-2 text-sm">
            @unless ($quotation->exists)
                <p class="text-slate-500">{{ __('Quotation number') }}: <span class="font-semibold text-slate-800">{{ $nextNumberPreview }}</span></p>
            @endunless
        </div>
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
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/70 shadow-sm p-6">
        <h2 class="font-semibold text-slate-900 mb-4 flex items-center gap-2">
            <span class="inline-flex h-6 w-6 items-center justify-center rounded-md bg-brand-50 text-brand-600">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path d="M4 4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4Zm3 2a1 1 0 0 0 0 2h6a1 1 0 1 0 0-2H7Zm0 4a1 1 0 0 0 0 2h6a1 1 0 1 0 0-2H7Zm0 4a1 1 0 1 0 0 2h3a1 1 0 1 0 0-2H7Z"/></svg>
            </span>
            {{ __('Quotation details') }}
        </h2>
        <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-5">
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Client') }}</label>
            <select name="client_id" id="pv-client" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('Select a client') }}</option>
                @foreach ($clients as $client)
                    <option value="{{ $client->id }}" data-default-vat="{{ $client->default_vat_rate }}"@if ($client->alert_note) data-alert="{{ $client->alert_note }}"@endif @if (auth()->user()->company->client_default_discount_enabled) data-default-discount="{{ $client->default_discount_percent }}"@endif @selected(old('client_id', $quotation->client_id) == $client->id)>{{ $client->display_name }}</option>
                @endforeach
            </select>
            @include('user.partials.client-alert')
            @include('user.partials.quick-add-client')
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Issue date') }}</label>
            <input type="date" name="issue_date" id="pv-issue-date" value="{{ old('issue_date', optional($quotation->issue_date)->format('Y-m-d')) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Expiry date') }}</label>
            <input type="date" name="expiry_date" value="{{ old('expiry_date', optional($quotation->expiry_date)->format('Y-m-d')) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            <p class="mt-1 text-xs text-slate-400">{{ __('Printed as "Valid until" on the quotation — leaving this blank is not allowed, since clients need to know when the offer expires.') }}</p>
        </div>
        @if ($salespersons->isNotEmpty())
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Salesperson (optional)') }}</label>
                <select name="salesperson_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($salespersons as $salesperson)
                        <option value="{{ $salesperson->id }}" @selected(old('salesperson_id', $quotation->salesperson_id) == $salesperson->id)>{{ $salesperson->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @if ($projects->isNotEmpty())
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Project (optional)') }}</label>
                <select name="project_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($projects as $project)
                        <option value="{{ $project->id }}" @selected(old('project_id', $quotation->project_id) == $project->id)>{{ $project->code }} - {{ $project->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        </div>
    </div>

    <div class="rounded-2xl border border-slate-200/70 bg-white shadow-sm">
        @include('user.partials.document-form.lines-header')
        @include('user.partials.document-form.lines-table', ['showLineDiscounts' => $showLineDiscounts, 'showCostPrice' => true])

        <div class="flex flex-col justify-between gap-6 rounded-b-2xl border-t border-slate-100 bg-slate-50/40 px-6 py-6 sm:flex-row">
            <div class="w-full max-w-xs">
                <h3 class="text-xs font-semibold uppercase text-slate-500 mb-2">{{ __('Bank details') }}</h3>
                <select name="bank_account_id" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($bankAccounts as $account)
                        <option value="{{ $account->id }}" @selected(old('bank_account_id', $quotation->bank_account_id) == $account->id)>{{ $account->name }}</option>
                    @endforeach
                </select>
                <p class="text-xs text-slate-400 mt-1">{{ __('Shown on the printed quotation so the client knows where to pay.') }}</p>

                <h3 class="text-xs font-semibold uppercase text-slate-500 mt-6 mb-2">{{ __('Stamp') }}</h3>
                @if ($company->stamp_path)
                    <img src="{{ Storage::url($company->stamp_path) }}" alt="{{ __('Company stamp') }}" class="h-16 w-16 rounded-lg object-cover border border-slate-200">
                @else
                    <a href="{{ route('app.settings.index') }}" class="inline-flex h-16 w-16 rounded-lg border border-dashed border-slate-200 items-center justify-center text-slate-300 text-xs text-center hover:border-brand-300">{{ __('+ Stamp') }}</a>
                @endif
            </div>
            <div class="w-full max-w-sm space-y-3 rounded-2xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
                @include('user.partials.document-form.totals-rows', ['doc' => $quotation])
                <div id="advance-received-row" class="flex justify-between items-center text-slate-500 pt-2 {{ $quotation->type === 'proforma' ? '' : 'hidden' }}">
                    <span>{{ __('Advance received') }}</span>
                    <input type="number" step="0.01" min="0" name="advance_received" id="advance_received" value="{{ old('advance_received', $quotation->advance_received ?? '') }}" placeholder="0.00" class="w-28 rounded-lg border border-slate-200 bg-white text-end focus:border-brand-500 focus:ring-brand-500">
                </div>
                <p id="advance-received-hint" class="text-xs text-slate-400 {{ $quotation->type === 'proforma' ? '' : 'hidden' }}">{{ __('Shown on the printed proforma as "Paid" with the remaining balance due.') }}</p>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/70 shadow-sm p-6">
        <label class="block text-sm font-medium text-slate-700">{{ __('Notes') }}</label>
        @include('user.partials.text-snippet-picker')
        <textarea name="notes" id="pv-notes" rows="3" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $quotation->notes) }}</textarea>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/70 shadow-sm p-6">
        <div class="flex items-start justify-between gap-4 mb-1">
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Terms & Conditions') }}</label>
                <p class="text-xs text-slate-400 mt-0.5">{{ __('Optional. Shown as its own bilingual page at the end of the PDF — numbered sections, English and Arabic side by side. No length limit, unlike Notes above.') }}</p>
            </div>
            <button type="button" id="add-terms-section" class="shrink-0 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('+ Add section') }}</button>
        </div>
        <div id="terms-sections-body" class="space-y-4 mt-3"></div>
    </div>

    @if ($quotation->exists)
        <p class="text-xs text-slate-400">{{ __('Manage attachments from the quotation page after saving.') }}</p>
    @else
        <p class="text-xs text-slate-400">{{ __('Attachments can be added once the quotation is saved.') }}</p>
    @endif
    @include('user.partials.document-form.action-bar', ['cancelRoute' => route('app.quotations.index'), 'sendLabel' => __('Save & issue')])
</form>

@php
    $catalogJson = \Illuminate\Support\Js::from($items->map(function ($i) {
        return [
            'id' => $i->id,
            'name' => $i->display_name,
            'name_ar' => $i->name_ar,
            'sku' => $i->sku,
            'unit_price' => (float) $i->unit_price,
            'vat_rate' => (float) $i->vat_rate,
            'barcode' => $i->barcode,
            'units' => collect($i->baseUnit ? [['id' => $i->baseUnit->id, 'label' => $i->baseUnit->label(), 'price' => (float) $i->unit_price]] : [])
                ->merge($i->itemUnits->map(fn ($iu) => ['id' => $iu->unit_id, 'label' => $iu->unit?->label(), 'price' => (float) $i->priceForUnit($iu->unit_id)]))
                ->values(),
        ];
    })->values());
    $existingJson = \Illuminate\Support\Js::from($existingItems->map(function ($i) {
        return ['item_id' => $i->item_id, 'unit_id' => $i->unit_id, 'description' => $i->description, 'quantity' => (float) $i->quantity, 'unit_price' => \App\Support\LineDiscount::formPrice($i), 'discount_type' => $i->discount_type, 'discount_value' => $i->discount_value !== null ? (float) $i->discount_value : null, 'cost_price' => $i->cost_price !== null ? (float) $i->cost_price : null, 'vat_rate' => (float) $i->vat_rate, 'is_optional' => (bool) $i->is_optional, 'optional_accepted' => (bool) $i->optional_accepted];
    })->values());
    $unitsJson = \Illuminate\Support\Js::from($units->map(fn ($u) => ['id' => $u->id, 'label' => $u->label()])->values());
    $termsSectionsJson = \Illuminate\Support\Js::from($quotation->terms_sections ?? []);
@endphp

<dialog id="preview-modal" class="rounded-2xl border border-slate-100 p-0 w-full max-w-2xl backdrop:bg-slate-900/40">
    <div class="p-6">
        <div class="flex items-start justify-between mb-4">
            <h3 class="text-lg font-bold text-slate-900">{{ __('Document preview') }}</h3>
            <button type="button" onclick="document.getElementById('preview-modal').close()" class="text-slate-400 hover:text-slate-600">✕</button>
        </div>
        <div class="flex justify-between items-start">
            <div>
                <h2 class="text-xl font-bold text-slate-900">{{ $company->name }}</h2>
                @if ($company->vat_number)<p class="text-sm text-slate-500">{{ __('VAT') }}: {{ $company->vat_number }}</p>@endif
            </div>
            <div class="text-end text-sm text-slate-500">
                <p id="preview-date"></p>
            </div>
        </div>
        <p class="mt-4 text-sm text-slate-500">{{ __('Client') }}: <span id="preview-client" class="font-medium text-slate-800"></span></p>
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
                <div id="preview-totals" class="space-y-1"></div>
            </div>
        </div>
        <p id="preview-notes" class="mt-4 text-sm text-slate-500"></p>
    </div>
</dialog>

<script>
const CATALOG = {!! $catalogJson !!};
const EXISTING = {!! $existingJson !!};
const ALL_UNITS = {!! $unitsJson !!};
const EXISTING_TERMS = {!! $termsSectionsJson !!};

const tbody = document.getElementById('items-body');
let rowIndex = 0;

// Drag-and-drop line reordering: dragging only starts from the grip
// handle (never from an input/select inside the row, so text selection
// and normal field interaction stay untouched), then moves the whole
// <tr> to wherever the pointer is over another row. Input `name`
// attributes keep their original items[N] index after a move — the
// server re-ranks sort_order from submission order, not that index.
let draggedRow = null;

tbody.addEventListener('dragstart', (e) => {
    const handle = e.target.closest('[data-role="drag-handle"]');
    if (!handle) return;
    draggedRow = handle.closest('tr');
    draggedRow.classList.add('opacity-40');
    e.dataTransfer.effectAllowed = 'move';
});

tbody.addEventListener('dragend', () => {
    if (draggedRow) draggedRow.classList.remove('opacity-40');
    draggedRow = null;
});

tbody.addEventListener('dragover', (e) => {
    if (!draggedRow) return;
    e.preventDefault();
    const targetRow = e.target.closest('tr');
    if (!targetRow || targetRow === draggedRow) return;
    const rect = targetRow.getBoundingClientRect();
    const before = (e.clientY - rect.top) / rect.height < 0.5;
    tbody.insertBefore(draggedRow, before ? targetRow : targetRow.nextSibling);
});

let CURRENCY_SYMBOL = '{{ \App\Support\Money::symbol() }}';
function fmt(n) {
    return CURRENCY_SYMBOL + ' ' + (Math.round(n * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

@include('user.partials.item-picker', ['priceMap' => \App\Models\PriceList::clientPriceMap(), 'breakMap' => \App\Models\PriceList::clientBreakMap()])

@include('user.partials.client-price-hint')
@include('user.partials.document-form.line-engine', ['showLineDiscounts' => $showLineDiscounts, 'showCostPrice' => true, 'showOptionalLines' => true, 'defaultVat' => \App\Models\TaxRate::defaultRate(auth()->user()->company_id)])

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

        addRow({ item_id: item.id, description: item.name, quantity: 1, unit_price: (typeof defaultPriceFor === 'function' ? defaultPriceFor(item) : item.unit_price), vat_rate: clientVatOverride(item.vat_rate) });
    }, @json(__('Scan barcode')), @json(__('Point the camera at the item\'s barcode to add it as a line.')));
});
document.getElementById('discount_value').addEventListener('input', recalc);
document.getElementById('discount_type').addEventListener('change', recalc);

// Default customer discount: see the matching block on the invoice form.
(function () {
    const clientSelect = document.getElementById('pv-client');
    const value = document.getElementById('discount_value');
    const type = document.getElementById('discount_type');
    if (! clientSelect || ! value || ! type) return;
    let touched = false;
    value.addEventListener('input', (e) => { if (e.isTrusted) touched = true; });
    type.addEventListener('change', (e) => { if (e.isTrusted) touched = true; });
    clientSelect.addEventListener('change', () => {
        const opt = clientSelect.selectedOptions[0];
        if (! opt || opt.dataset.defaultDiscount === undefined || touched) return;
        const pct = parseFloat(opt.dataset.defaultDiscount) || 0;
        type.value = 'percentage';
        value.value = pct > 0 ? pct : 0;
        value.dispatchEvent(new Event('input'));
    });
})();

if (EXISTING.length) {
    EXISTING.forEach(addRow);
} else {
    addRow();
}

// Terms & Conditions: a repeatable list of numbered sections, each with
// a bilingual title and zero or more bilingual paragraphs (an optional
// small sub-heading + the paragraph text itself, English and Arabic
// side by side) — see documents.print.pdf-terms-and-conditions for how
// this renders. Kept deliberately simpler than the line-items table
// above (no drag reorder, no live totals) since order rarely matters
// for a terms page and the content itself is the point, not a grid.
function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

const termsBody = document.getElementById('terms-sections-body');
let termsSectionIndex = 0;

function addTermsSection(section) {
    section = section || { title_en: '', title_ar: '', paragraphs: [] };
    const si = termsSectionIndex++;
    const div = document.createElement('div');
    div.className = 'rounded-xl border border-slate-200 p-4';
    div.innerHTML = `
        <div class="flex items-start gap-3">
            <div class="flex-1 grid sm:grid-cols-2 gap-3">
                <input type="text" name="terms_sections[${si}][title_en]" placeholder="${escapeHtml(@json(__('Section title (English)')))}" value="${escapeHtml(section.title_en)}" class="w-full rounded-lg border border-slate-200 text-sm font-medium focus:border-brand-500 focus:ring-brand-500">
                <input type="text" dir="rtl" name="terms_sections[${si}][title_ar]" placeholder="${escapeHtml(@json(__('Section title (Arabic)')))}" value="${escapeHtml(section.title_ar)}" class="w-full rounded-lg border border-slate-200 text-sm font-medium focus:border-brand-500 focus:ring-brand-500">
            </div>
            <button type="button" data-role="remove-section" title="${escapeHtml(@json(__('Remove section')))}" class="shrink-0 text-slate-400 hover:text-red-600">&times;</button>
        </div>
        <div data-role="paragraphs" class="space-y-3 mt-3"></div>
        <button type="button" data-role="add-paragraph" class="mt-2 text-xs font-semibold text-brand-600 hover:underline">${escapeHtml(@json(__('+ Add paragraph')))}</button>
    `;
    termsBody.appendChild(div);

    const paragraphsBody = div.querySelector('[data-role="paragraphs"]');
    let paragraphIndex = 0;

    function addParagraph(p) {
        p = p || { heading_en: '', heading_ar: '', body_en: '', body_ar: '' };
        const pi = paragraphIndex++;
        const pdiv = document.createElement('div');
        pdiv.className = 'rounded-lg bg-slate-50 p-3';
        pdiv.innerHTML = `
            <div class="flex items-start gap-2">
                <div class="flex-1 space-y-2">
                    <div class="grid sm:grid-cols-2 gap-2">
                        <input type="text" name="terms_sections[${si}][paragraphs][${pi}][heading_en]" placeholder="${escapeHtml(@json(__('Sub-heading (English, optional)')))}" value="${escapeHtml(p.heading_en)}" class="w-full rounded-lg border border-slate-200 text-xs focus:border-brand-500 focus:ring-brand-500">
                        <input type="text" dir="rtl" name="terms_sections[${si}][paragraphs][${pi}][heading_ar]" placeholder="${escapeHtml(@json(__('Sub-heading (Arabic, optional)')))}" value="${escapeHtml(p.heading_ar)}" class="w-full rounded-lg border border-slate-200 text-xs focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div class="grid sm:grid-cols-2 gap-2">
                        <textarea name="terms_sections[${si}][paragraphs][${pi}][body_en]" rows="3" placeholder="${escapeHtml(@json(__('English text')))}" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">${escapeHtml(p.body_en)}</textarea>
                        <textarea dir="rtl" name="terms_sections[${si}][paragraphs][${pi}][body_ar]" rows="3" placeholder="${escapeHtml(@json(__('Arabic text')))}" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">${escapeHtml(p.body_ar)}</textarea>
                    </div>
                </div>
                <button type="button" data-role="remove-paragraph" title="${escapeHtml(@json(__('Remove paragraph')))}" class="shrink-0 text-slate-400 hover:text-red-600">&times;</button>
            </div>
        `;
        paragraphsBody.appendChild(pdiv);
        pdiv.querySelector('[data-role="remove-paragraph"]').addEventListener('click', () => pdiv.remove());
    }

    // A brand-new section (nothing loaded into it yet) starts with one
    // blank paragraph ready to type into, instead of making every
    // section need an extra click before it can hold any text.
    (section.paragraphs && section.paragraphs.length ? section.paragraphs : [null]).forEach(addParagraph);

    div.querySelector('[data-role="remove-section"]').addEventListener('click', () => div.remove());
    div.querySelector('[data-role="add-paragraph"]').addEventListener('click', () => addParagraph());
}

document.getElementById('add-terms-section').addEventListener('click', () => addTermsSection());
EXISTING_TERMS.forEach(addTermsSection);

document.getElementById('quotation-form').addEventListener('submit', (e) => {
    if (!tbody.querySelector('tr')) {
        e.preventDefault();
        alert(@json(__('Add at least one line item.')));
    }
});

document.querySelectorAll('.type-tab').forEach(btn => {
    btn.addEventListener('click', () => {
        document.getElementById('type-input').value = btn.dataset.typeTab;
        document.querySelectorAll('.type-tab').forEach(b => {
            const active = b === btn;
            b.classList.toggle('bg-slate-900', active);
            b.classList.toggle('text-white', active);
            b.classList.toggle('text-slate-500', ! active);
        });
        const isProforma = btn.dataset.typeTab === 'proforma';
        document.getElementById('advance-received-row').classList.toggle('hidden', ! isProforma);
        document.getElementById('advance-received-hint').classList.toggle('hidden', ! isProforma);
        if (! isProforma) document.getElementById('advance_received').value = '';
    });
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
    const clientSelect = document.getElementById('pv-client');
    document.getElementById('preview-client').textContent = clientSelect.selectedOptions[0]?.text || '—';
    document.getElementById('preview-date').textContent = document.getElementById('pv-issue-date').value || '';
    document.getElementById('preview-notes').textContent = document.getElementById('pv-notes').value || '';

    const t = computeTotals();
    const rows = [];
    tbody.querySelectorAll('tr').forEach(tr => {
        const description = escapeHtml(tr.querySelector('[data-role="description"]').value);
        const q = parseFloat(tr.querySelector('[data-role="quantity"]').value) || 0;
        const list = parseFloat(tr.querySelector('[data-role="unit_price"]').value) || 0;
        const p = netPrice(tr);
        const priceCell = p < list - 0.004
            ? `<span class="block text-xs text-slate-400 line-through">${fmt(list)}</span>${fmt(p)}`
            : fmt(p);
        rows.push(`<tr class="border-b border-slate-50"><td class="py-2">${description}</td><td class="py-2 text-end">${q}</td><td class="py-2 text-end">${priceCell}</td><td class="py-2 text-end">${fmt(q * p)}</td></tr>`);
    });
    document.getElementById('preview-items').innerHTML = rows.join('');
    const line = (label, value, cls) => `<div class="flex justify-between ${cls || 'text-slate-500'}"><span>${label}</span><span>${value}</span></div>`;
    document.getElementById('preview-totals').innerHTML =
        line(@json(__('Subtotal')), fmt(t.gross)) +
        (t.lineDiscount > 0.004 ? line(@json(__('Item discounts')), '-' + fmt(t.lineDiscount)) : '') +
        (t.discount > 0.004 ? line(@json(__('Discount')), '-' + fmt(t.discount)) : '') +
        line(@json(__('Total before VAT')), fmt(t.taxable)) +
        line(@json(__('VAT')), fmt(t.vat)) +
        line(@json(__('Total')), fmt(t.total), 'font-bold text-slate-900 border-t border-slate-100 pt-1');

    document.getElementById('preview-modal').showModal();
});
</script>
@endsection
