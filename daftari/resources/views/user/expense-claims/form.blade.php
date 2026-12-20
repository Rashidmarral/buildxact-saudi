@extends('layouts.app')

@section('title', $claim->exists ? __('Edit claim') : __('New expense claim'))

@section('content')
@php
    $existing = old('items', $claim->exists ? $claim->items->map(fn ($i) => [
        'expense_date' => $i->expense_date->format('Y-m-d'), 'expense_category_id' => $i->expense_category_id, 'vendor_name' => $i->vendor_name,
        'description' => $i->description, 'gross_amount' => $i->gross_amount, 'tax_category' => $i->tax_category,
        'kind' => $i->kind, 'quantity' => $i->quantity,
    ])->all() : [['expense_date' => now()->toDateString(), 'tax_category' => 'standard_15']]);
@endphp
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ $claim->exists ? __('Edit claim :n', ['n' => $claim->claim_number]) : __('New expense claim') }}</h1>
    <a href="{{ $claim->exists ? route('app.expense-claims.show', $claim) : route('app.expense-claims.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Cancel') }}</a>
</div>

@if ($errors->any())
    <div class="mb-6 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700"><ul class="list-disc ps-5 space-y-1">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif

<form method="POST" action="{{ $claim->exists ? route('app.expense-claims.update', $claim) : route('app.expense-claims.store') }}" class="space-y-6" id="claim-form">
    @csrf
    @if ($claim->exists) @method('PUT') @endif

    <div class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-2 gap-5">
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Title') }}</label>
            <input type="text" name="title" required maxlength="150" value="{{ old('title', $claim->title) }}" placeholder="{{ __('e.g. Client visit trip, December') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Notes') }}</label>
            <input type="text" name="notes" maxlength="2000" value="{{ old('notes', $claim->notes) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        @include('user.partials.cost-centre-select', ['selected' => $claim->cost_center_id, 'caps' => true])
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <div class="flex items-center justify-between mb-4">
            <h2 class="font-semibold text-slate-900">{{ __('Expenses') }}</h2>
            <button type="button" id="add-line" class="rounded-lg border border-brand-200 bg-brand-50 px-3 py-1.5 text-sm font-semibold text-brand-700 hover:bg-brand-100">+ {{ __('Add expense') }}</button>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-slate-500 border-b border-slate-100">
                        @if ($rates['mileage'] > 0 || $rates['per_diem'] > 0)<th class="py-2 pe-2 font-medium text-start w-32">{{ __('Type') }}</th>@endif
                        <th class="py-2 pe-2 font-medium text-start w-36">{{ __('Date') }}</th>
                        <th class="py-2 pe-2 font-medium text-start">{{ __('Description') }}</th>
                        <th class="py-2 pe-2 font-medium text-start">{{ __('Vendor') }}</th>
                        <th class="py-2 pe-2 font-medium text-start w-44">{{ __('Category') }}</th>
                        <th class="py-2 pe-2 font-medium text-start w-36">{{ __('VAT') }}</th>
                        @if ($rates['mileage'] > 0 || $rates['per_diem'] > 0)<th class="py-2 pe-2 font-medium text-end w-24">{{ __('Km / days') }}</th>@endif
                        <th class="py-2 pe-2 font-medium text-end w-32">{{ __('Amount (incl. VAT)') }}</th>
                        <th class="w-10"></th>
                    </tr>
                </thead>
                <tbody id="lines"></tbody>
            </table>
        </div>
        <div class="mt-4 flex justify-end text-sm"><span class="text-slate-500 me-3">{{ __('Total') }}</span><span id="claim-total" class="font-bold text-slate-900">0.00</span></div>
    </div>

    <div class="flex flex-wrap justify-end gap-3">
        <button type="submit" name="action" value="save" class="rounded-lg border border-slate-200 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 hover:border-slate-300">{{ __('Save as draft') }}</button>
        <button type="submit" name="action" value="submit" class="rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Submit for approval') }}</button>
    </div>
    <p class="text-xs text-slate-400">{{ __('You can attach receipts on the claim page after saving.') }}</p>
</form>

<script>
(function () {
    const body = document.getElementById('lines');
    const CATS = @json($categories->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values());
    const TAX = {standard_15: @json(__('Standard 15%')), zero_rated: @json(__('Zero-rated')), exempt: @json(__('Exempt'))};
    const REMOVE = @json(__('Remove'));
    const RATES = @json($rates);
    const KINDS = {expense: @json(__('Expense'))};
    if (RATES.mileage > 0) KINDS.mileage = @json(__('Mileage'));
    if (RATES.per_diem > 0) KINDS.per_diem = @json(__('Per diem'));
    const HAS_KINDS = Object.keys(KINDS).length > 1;
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const FIELD = 'w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500';
    let n = 0;

    function addLine(d) {
        const i = n++;
        const tr = document.createElement('tr');
        tr.className = 'border-b border-slate-50 last:border-0';
        const kind = d.kind || 'expense';
        tr.innerHTML = `
            ${HAS_KINDS ? `<td class="py-2 pe-2"><select name="items[${i}][kind]" data-kind class="${FIELD}">${Object.entries(KINDS).map(([k, v]) => `<option value="${k}" ${kind === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></td>` : ''}
            <td class="py-2 pe-2"><input type="date" required name="items[${i}][expense_date]" value="${esc(d.expense_date)}" class="${FIELD}"></td>
            <td class="py-2 pe-2"><input type="text" required maxlength="255" name="items[${i}][description]" value="${esc(d.description)}" class="${FIELD}"></td>
            <td class="py-2 pe-2"><input type="text" maxlength="255" name="items[${i}][vendor_name]" value="${esc(d.vendor_name)}" class="${FIELD}"></td>
            <td class="py-2 pe-2"><select name="items[${i}][expense_category_id]" class="${FIELD}"><option value="">—</option>${CATS.map(c => `<option value="${c.id}" ${String(d.expense_category_id) === String(c.id) ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select></td>
            <td class="py-2 pe-2"><select name="items[${i}][tax_category]" class="${FIELD}">${Object.entries(TAX).map(([k, v]) => `<option value="${k}" ${(d.tax_category || 'standard_15') === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></td>
            ${HAS_KINDS ? `<td class="py-2 pe-2"><input type="number" step="0.01" min="0.01" name="items[${i}][quantity]" value="${esc(d.quantity)}" data-qty class="${FIELD} text-end"></td>` : ''}
            <td class="py-2 pe-2"><input type="number" step="0.01" min="0.01" name="items[${i}][gross_amount]" value="${esc(d.gross_amount)}" data-amount class="${FIELD} text-end"></td>
            <td class="py-2"><button type="button" data-remove title="${esc(REMOVE)}" class="rounded-lg p-1.5 text-slate-300 hover:bg-red-50 hover:text-red-600">&times;</button></td>`;
        tr.querySelector('[data-remove]').addEventListener('click', () => { tr.remove(); total(); });
        tr.querySelector('[data-amount]').addEventListener('input', total);
        const kindSel = tr.querySelector('[data-kind]');
        const qty = tr.querySelector('[data-qty]');
        const amount = tr.querySelector('[data-amount]');
        const tax = tr.querySelector(`[name="items[${i}][tax_category]"]`);
        function applyKind() {
            const k = kindSel ? kindSel.value : 'expense';
            const allowance = k !== 'expense';
            if (qty) { qty.disabled = !allowance; if (!allowance) qty.value = ''; }
            amount.readOnly = allowance;
            amount.required = !allowance;
            tax.disabled = allowance;
            if (allowance) {
                amount.value = ((parseFloat(qty.value) || 0) * (RATES[k] || 0)).toFixed(2);
            }
            total();
        }
        if (kindSel) { kindSel.addEventListener('change', applyKind); qty.addEventListener('input', applyKind); }
        body.appendChild(tr);
        applyKind();
    }
    function total() {
        const sum = [...body.querySelectorAll('[data-amount]')].reduce((s, el) => s + (parseFloat(el.value) || 0), 0);
        document.getElementById('claim-total').textContent = sum.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }
    document.getElementById('add-line').addEventListener('click', () => addLine({expense_date: new Date().toISOString().slice(0, 10), tax_category: 'standard_15'}));
    @json($existing).forEach(addLine);
})();
</script>
@endsection
