@extends('layouts.app')

@section('title', $recurringInvoice->exists ? __('Edit Recurring Invoice') : __('New Recurring Invoice'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $recurringInvoice->exists ? __('Edit recurring invoice') : __('New recurring invoice') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('A draft invoice is generated automatically each time this schedule runs.') }}</p>
    </div>
    <div class="flex items-center gap-3">
        <button type="submit" form="recurring-invoice-form" class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save') }}</button>
        <a href="{{ route('app.recurring-invoices.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
    </div>
</div>

<form method="POST" action="{{ $recurringInvoice->exists ? route('app.recurring-invoices.update', $recurringInvoice) : route('app.recurring-invoices.store') }}" id="recurring-invoice-form" class="space-y-6">
    @csrf
    @if ($recurringInvoice->exists) @method('PUT') @endif

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <h2 class="font-semibold text-slate-900 mb-4 flex items-center gap-2">
            <span class="inline-flex h-6 w-6 items-center justify-center rounded-md bg-brand-50 text-brand-600">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path d="M4 4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4Zm3 2a1 1 0 0 0 0 2h6a1 1 0 1 0 0-2H7Zm0 4a1 1 0 0 0 0 2h6a1 1 0 1 0 0-2H7Zm0 4a1 1 0 1 0 0 2h3a1 1 0 1 0 0-2H7Z"/></svg>
            </span>
            {{ __('Schedule details') }}
        </h2>
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
        <div class="lg:col-span-3">
            <label class="block text-sm font-medium text-slate-700">{{ __('Title') }}</label>
            <input type="text" name="title" required value="{{ old('title', $recurringInvoice->title) }}" placeholder="{{ __('e.g. Monthly retainer — Acme Co') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Client') }}</label>
            <select name="client_id" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('Select a client') }}</option>
                @foreach ($clients as $client)
                    <option value="{{ $client->id }}" @selected(old('client_id', $recurringInvoice->client_id) == $client->id)>{{ $client->display_name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Type') }}</label>
            <select name="type" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="standard" @selected(old('type', $recurringInvoice->type ?? 'standard') === 'standard')>{{ __('Standard (B2B)') }}</option>
                <option value="simplified" @selected(old('type', $recurringInvoice->type ?? 'standard') === 'simplified')>{{ __('Simplified (B2C)') }}</option>
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Frequency') }}</label>
            <select name="frequency" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                @foreach (['weekly' => __('Weekly'), 'monthly' => __('Monthly'), 'quarterly' => __('Quarterly'), 'yearly' => __('Yearly')] as $value => $label)
                    <option value="{{ $value }}" @selected(old('frequency', $recurringInvoice->frequency ?? 'monthly') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Start date') }}</label>
            <input type="date" name="start_date" value="{{ old('start_date', optional($recurringInvoice->start_date)->format('Y-m-d')) }}" required @if($recurringInvoice->exists) readonly @endif class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 read-only:bg-slate-50 read-only:text-slate-400">
            @if ($recurringInvoice->exists)
                <p class="text-xs text-slate-400 mt-1">{{ __('Next invoice date') }}: {{ optional($recurringInvoice->next_run_date)->format('Y-m-d') }}</p>
            @endif
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('End date (optional)') }}</label>
            <input type="date" name="end_date" value="{{ old('end_date', optional($recurringInvoice->end_date)->format('Y-m-d')) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            <p class="text-xs text-slate-400 mt-1">{{ __('Leave blank to run indefinitely until paused or cancelled.') }}</p>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Payment terms (days)') }}</label>
            <input type="number" name="due_days" min="0" max="365" required value="{{ old('due_days', $recurringInvoice->due_days ?? 30) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        @if ($salespersons->isNotEmpty())
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Salesperson (optional)') }}</label>
                <select name="salesperson_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($salespersons as $salesperson)
                        <option value="{{ $salesperson->id }}" @selected(old('salesperson_id', $recurringInvoice->salesperson_id) == $salesperson->id)>{{ $salesperson->name }}</option>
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
                        <option value="{{ $project->id }}" @selected(old('project_id', $recurringInvoice->project_id) == $project->id)>{{ $project->code }} - {{ $project->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Bank account (optional)') }}</label>
            <select name="bank_account_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('None') }}</option>
                @foreach ($bankAccounts as $account)
                    <option value="{{ $account->id }}" @selected(old('bank_account_id', $recurringInvoice->bank_account_id) == $account->id)>{{ $account->name }}</option>
                @endforeach
            </select>
        </div>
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
            <button type="button" id="add-row" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Add line') }}</button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm" id="items-table">
                <thead>
                    <tr class="text-left text-slate-500 border-b border-slate-100">
                        <th class="py-2 pe-3 font-medium w-1/4">{{ __('Item') }}</th>
                        <th class="py-2 pe-3 font-medium">{{ __('Description') }}</th>
                        <th class="py-2 pe-3 font-medium w-20">{{ __('Qty') }}</th>
                        <th class="py-2 pe-3 font-medium w-28">{{ __('Unit') }}</th>
                        <th class="py-2 pe-3 font-medium w-28">{{ __('Unit price') }}</th>
                        @if (auth()->user()->company->line_discounts_enabled)
                            <th class="py-2 pe-3 font-medium w-36">{{ __('Discount / unit') }}</th>
                        @endif
                        <th class="py-2 pe-3 font-medium w-24">{{ __('VAT %') }}</th>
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
                        <input type="number" step="0.01" min="0" name="discount_value" id="discount_value" value="{{ old('discount_value', $recurringInvoice->discount_value ?? 0) }}" class="w-20 rounded-lg border border-slate-200 bg-white text-end focus:border-brand-500 focus:ring-brand-500">
                        <select name="discount_type" id="discount_type" class="rounded-lg border border-slate-200 bg-white text-xs focus:border-brand-500 focus:ring-brand-500">
                            <option value="fixed" @selected(old('discount_type', $recurringInvoice->discount_type ?? 'fixed') === 'fixed')>{{ __('Fixed') }}</option>
                            <option value="percentage" @selected(old('discount_type', $recurringInvoice->discount_type ?? 'fixed') === 'percentage')>%</option>
                        </select>
                    </div>
                </div>
                <div class="flex justify-between text-slate-500"><span>{{ __('VAT') }}</span><span id="summary-vat" class="font-medium text-slate-700">{{ \App\Support\Money::format(0) }}</span></div>
                <div class="flex justify-between font-bold text-slate-900 text-base pt-2 border-t border-slate-200"><span>{{ __('Total') }}</span><span id="summary-total">{{ \App\Support\Money::format(0) }}</span></div>
                <div class="flex justify-between items-center text-slate-500">
                    <span>{{ __('Retention %') }}</span>
                    <input type="number" step="0.01" min="0" max="100" name="retention_rate" id="retention_rate" value="{{ old('retention_rate', $recurringInvoice->retention_rate ?? 0) }}" class="w-28 rounded-lg border border-slate-200 bg-white text-end focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-2">
        <h2 class="text-sm font-semibold text-slate-900">{{ __('Automatic issuing') }}</h2>
        <div class="rounded-lg border border-slate-100 p-3 space-y-2">
            <p class="text-sm font-medium text-slate-700">{{ __('Yearly price increase (optional)') }}</p>
            <div class="flex flex-wrap items-center gap-2 text-sm text-slate-600">
                {{ __('Raise every line by') }}
                <input type="number" name="uplift_percent" step="0.01" min="0" max="100" value="{{ old('uplift_percent', $recurringInvoice->uplift_percent ? (float) $recurringInvoice->uplift_percent : '') }}" placeholder="0" class="w-24 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                % {{ __('every') }}
                <input type="number" name="uplift_every_months" min="1" max="60" value="{{ old('uplift_every_months', $recurringInvoice->uplift_every_months ?? 12) }}" class="w-20 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                {{ __('months') }}
            </div>
            <p class="text-xs text-slate-500">{{ __('Applied when the invoice due on or after each anniversary is generated, and kept for all later invoices. Leave empty for no increase.') }}@if ($recurringInvoice->last_uplift_at) {{ __('Last increase:') }} {{ $recurringInvoice->last_uplift_at->format('Y-m-d') }}.@endif</p>
        </div>

        <input type="hidden" name="auto_issue" value="0">
        <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="auto_issue" value="1" class="rounded border-slate-300" @checked(old('auto_issue', $recurringInvoice->auto_issue))> {{ __('Issue each invoice automatically instead of leaving it as a draft') }}</label>
        <input type="hidden" name="auto_email" value="0">
        <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="auto_email" value="1" class="rounded border-slate-300" @checked(old('auto_email', $recurringInvoice->auto_email))> {{ __('Also email it to the client') }}</label>
        <p class="text-xs text-slate-500">{{ __('Issuing posts the invoice to the ledger (and queues it for ZATCA). Invoices that need approval, belong to a client on credit hold, need a cost center, or fall in a locked period stay drafts and you are notified.') }}</p>
        @if ($recurringInvoice->last_auto_issue_note)
            <p class="text-xs font-medium text-amber-700">{{ __('Last run') }}: {{ $recurringInvoice->last_auto_issue_note }}</p>
        @endif
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <label class="block text-sm font-medium text-slate-700">{{ __('Notes') }}</label>
        @if (auth()->user()->company->customer_po_enabled)
            <label class="block text-sm font-medium text-slate-700 mb-1">{{ __('Customer PO number') }}</label>
            <input type="text" name="customer_po" maxlength="100" value="{{ old('customer_po', $recurringInvoice->customer_po) }}" class="mb-4 w-full rounded-lg border border-slate-200 sm:max-w-sm focus:border-brand-500 focus:ring-brand-500">
        @endif
        <textarea name="notes" rows="3" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $recurringInvoice->notes) }}</textarea>
    </div>
</form>

@php
    $catalogJson = \Illuminate\Support\Js::from($items->map(function ($i) {
        return [
            'id' => $i->id,
            'name' => $i->display_name,
            'name_ar' => $i->name_ar,
            'sku' => $i->sku,
            'barcode' => $i->barcode,
            'unit_price' => (float) $i->unit_price,
            'vat_rate' => (float) $i->vat_rate,
            'units' => collect($i->baseUnit ? [['id' => $i->baseUnit->id, 'label' => $i->baseUnit->label(), 'price' => (float) $i->unit_price]] : [])
                ->merge($i->itemUnits->map(fn ($iu) => ['id' => $iu->unit_id, 'label' => $iu->unit?->label(), 'price' => (float) $i->priceForUnit($iu->unit_id)]))
                ->values(),
        ];
    })->values());
    $existingJson = \Illuminate\Support\Js::from($existingItems->map(function ($i) {
        return ['item_id' => $i->item_id, 'unit_id' => $i->unit_id, 'description' => $i->description, 'quantity' => (float) $i->quantity, 'unit_price' => \App\Support\LineDiscount::formPrice($i), 'vat_rate' => (float) $i->vat_rate, 'discount_type' => $i->discount_type, 'discount_value' => $i->discount_value !== null ? (float) $i->discount_value : null];
    })->values());
    $unitsJson = \Illuminate\Support\Js::from($units->map(fn ($u) => ['id' => $u->id, 'label' => $u->label()])->values());
@endphp

<script>
const CATALOG = {!! $catalogJson !!};
const ALL_UNITS = {!! $unitsJson !!};
const EXISTING = {!! $existingJson !!};

const tbody = document.getElementById('items-body');
let rowIndex = 0;

const CURRENCY_SYMBOL = '{{ \App\Support\Money::symbol() }}';
function fmt(n) {
    return CURRENCY_SYMBOL + ' ' + (Math.round(n * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

@include('user.partials.item-picker')

const LINE_DISCOUNTS = @json((bool) auth()->user()->company->line_discounts_enabled);

function discountCellHtml(i, data) {
    if (! LINE_DISCOUNTS) return '';
    const type = data.discount_type === 'percent' ? 'percent' : 'fixed';
    return `<td class="py-2 pe-3"><div class="flex gap-1"><input type="number" step="0.01" min="0" name="items[${i}][discount_value]" data-role="discount_value" value="${data.discount_value ?? ''}" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"><select name="items[${i}][discount_type]" data-role="discount_type" class="rounded-lg border border-slate-200 text-sm"><option value="fixed" ${type === 'fixed' ? 'selected' : ''}>{{ \App\Support\Money::symbol() ?? 'SAR' }}</option><option value="percent" ${type === 'percent' ? 'selected' : ''}>%</option></select></div></td>`;
}

function netPrice(tr) {
    const list = parseFloat(tr.querySelector('[data-role="unit_price"]').value) || 0;
    if (! LINE_DISCOUNTS) return list;
    const d = parseFloat(tr.querySelector('[data-role="discount_value"]').value) || 0;
    const t = tr.querySelector('[data-role="discount_type"]').value;
    return Math.max(0, t === 'percent' ? list * (1 - d / 100) : list - d);
}

function addRow(data) {
    data = data || { item_id: '', description: '', quantity: 1, unit_price: 0, vat_rate: {{ \App\Models\TaxRate::defaultRate(auth()->user()->company_id) }} };
    const i = rowIndex++;
    const tr = document.createElement('tr');
    tr.className = 'border-b border-slate-50 hover:bg-slate-50/70';
    tr.innerHTML = `
        <td class="py-2 pe-3">${itemCellHtml(i, data)}</td>
        <td class="py-2 pe-3"><input type="text" name="items[${i}][description]" data-role="description" value="${escapeHtml(data.description || '')}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0.01" name="items[${i}][quantity]" data-role="quantity" value="${data.quantity}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><select name="items[${i}][unit_id]" data-role="unit" disabled class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></select></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" name="items[${i}][unit_price]" data-role="unit_price" value="${data.unit_price}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        ${discountCellHtml(i, data)}
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" max="100" name="items[${i}][vat_rate]" data-role="vat_rate" value="${data.vat_rate}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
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
    tr.querySelectorAll('[data-role="discount_type"]').forEach(el => el.addEventListener('change', recalc));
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

function recalc() {
    let subtotal = 0, vat = 0;
    tbody.querySelectorAll('tr').forEach(tr => {
        const q = parseFloat(tr.querySelector('[data-role="quantity"]').value) || 0;
        const p = netPrice(tr);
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

function discountAmount(subtotal) {
    const value = parseFloat(document.getElementById('discount_value').value) || 0;
    return document.getElementById('discount_type').value === 'percentage' ? subtotal * value / 100 : value;
}

document.getElementById('add-row').addEventListener('click', () => addRow());
document.getElementById('discount_value').addEventListener('input', recalc);
document.getElementById('discount_type').addEventListener('change', recalc);
document.getElementById('retention_rate').addEventListener('input', recalc);

if (EXISTING.length) {
    EXISTING.forEach(addRow);
} else {
    addRow();
}

document.getElementById('recurring-invoice-form').addEventListener('submit', (e) => {
    if (!tbody.querySelector('tr')) {
        e.preventDefault();
        alert(@json(__('Add at least one line item.')));
    }
});
</script>
@endsection
