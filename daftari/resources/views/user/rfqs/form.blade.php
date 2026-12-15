@extends('layouts.app')

@section('title', $rfq->exists ? __('Edit request for quotation') : __('New request for quotation'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ $rfq->exists ? __('Edit request for quotation') : __('New request for quotation') }}</h1>
    <div class="flex items-center gap-3">
        <a href="{{ $rfq->exists ? route('app.rfqs.show', $rfq) : route('app.rfqs.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Cancel') }}</a>
        <button type="submit" form="rfq-form" class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save') }}</button>
    </div>
</div>

@if ($errors->any())
    <div class="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"><ul class="list-disc ps-4">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif

<form method="POST" action="{{ $rfq->exists ? route('app.rfqs.update', $rfq) : route('app.rfqs.store') }}" id="rfq-form" class="space-y-6">
    @csrf
    @if ($rfq->exists) @method('PUT') @endif
    @if ($requisition)
        <input type="hidden" name="purchase_requisition_id" value="{{ $requisition->id }}">
        <p class="rounded-lg border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-800">{{ __('Created from purchase requisition :number — the items are prefilled.', ['number' => $requisition->requisition_number]) }}</p>
    @endif

    <div class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-2 gap-5">
        <div class="sm:col-span-2">
            <label class="block text-sm font-medium text-slate-700">{{ __('Title') }}</label>
            <input type="text" name="title" value="{{ old('title', $rfq->title) }}" required maxlength="255" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Needed by') }}</label>
            <input type="date" name="needed_by_date" value="{{ old('needed_by_date', optional($rfq->needed_by_date)->format('Y-m-d')) }}" class="mt-1 w-full rounded-lg border border-slate-200">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Suppliers should reply by') }}</label>
            <input type="date" name="response_deadline" value="{{ old('response_deadline', optional($rfq->response_deadline)->format('Y-m-d')) }}" class="mt-1 w-full rounded-lg border border-slate-200">
        </div>
        @if ($projects->isNotEmpty())
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Project (optional)') }}</label>
                <select name="project_id" class="mt-1 w-full rounded-lg border border-slate-200">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($projects as $project)<option value="{{ $project->id }}" @selected(old('project_id', $rfq->project_id) == $project->id)>{{ $project->code }} - {{ $project->name }}</option>@endforeach
                </select>
            </div>
        @endif
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <h2 class="font-semibold text-slate-900">{{ __('Items to quote') }}</h2>
            <button type="button" onclick="addRow()" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Add line') }}</button>
        </div>
        <table class="w-full text-sm">
            <thead><tr class="text-start text-slate-500 border-b border-slate-100">
                <th class="py-2 font-medium text-start">{{ __('Item (optional)') }}</th>
                <th class="py-2 font-medium text-start">{{ __('Description') }}</th>
                <th class="py-2 font-medium w-32 text-start">{{ __('Quantity') }}</th>
                <th class="py-2 font-medium w-40 text-start">{{ __('Unit') }}</th>
                <th class="py-2 w-10"></th>
            </tr></thead>
            <tbody id="items-body"></tbody>
        </table>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <h2 class="font-semibold text-slate-900 mb-1">{{ __('Suppliers to ask') }}</h2>
        <p class="text-xs text-slate-500 mb-3">{{ __('Pick at least one. A supplier with an email address receives the request when you send it.') }}</p>
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-2 max-h-64 overflow-y-auto">
            @foreach ($suppliers as $supplier)
                <label class="flex items-center gap-2 rounded-lg border border-slate-100 px-3 py-2 text-sm">
                    <input type="checkbox" name="suppliers[]" value="{{ $supplier->id }}" class="rounded border-slate-300" @checked(in_array($supplier->id, old('suppliers', $invitedIds)))>
                    <span class="flex-1 truncate">{{ $supplier->name }}</span>
                    @unless ($supplier->email)<span class="text-[10px] text-amber-600">{{ __('no email') }}</span>@endunless
                </label>
            @endforeach
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <label class="block text-sm font-medium text-slate-700">{{ __('Notes for suppliers') }}</label>
        <textarea name="notes" rows="3" class="mt-1 w-full rounded-lg border border-slate-200">{{ old('notes', $rfq->notes) }}</textarea>
    </div>
</form>

@php
    $itemCatalogJson = \Illuminate\Support\Js::from($items->map(fn ($i) => ['id' => $i->id, 'name' => $i->display_name ?? $i->name])->values());
    $unitsJson = \Illuminate\Support\Js::from($units->map(fn ($u) => ['id' => $u->id, 'label' => $u->label()])->values());
    $existingJson = \Illuminate\Support\Js::from(collect(old('items', $lines))->values());
@endphp
<script>
const ITEM_CATALOG = {!! $itemCatalogJson !!};
const ALL_UNITS = {!! $unitsJson !!};
const EXISTING = {!! $existingJson !!};
const tbody = document.getElementById('items-body');
let rowIndex = 0;
function escapeHtml(v) { return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
function addRow(data) {
    data = data || { item_id: '', description: '', quantity: 1, unit_id: '' };
    const i = rowIndex++;
    const tr = document.createElement('tr');
    tr.className = 'border-b border-slate-50 last:border-0';
    tr.innerHTML = `
        <td class="py-2 pe-2"><select name="items[${i}][item_id]" class="w-full rounded-lg border border-slate-200 text-sm"><option value="">${@json(__('Free text'))}</option>${ITEM_CATALOG.map(it => `<option value="${it.id}" ${String(it.id) === String(data.item_id) ? 'selected' : ''}>${escapeHtml(it.name)}</option>`).join('')}</select></td>
        <td class="py-2 pe-2"><input type="text" name="items[${i}][description]" value="${escapeHtml(data.description)}" required class="w-full rounded-lg border border-slate-200 text-sm"></td>
        <td class="py-2 pe-2"><input type="number" step="0.001" min="0.001" name="items[${i}][quantity]" value="${data.quantity}" required class="w-full rounded-lg border border-slate-200 text-sm"></td>
        <td class="py-2 pe-2"><select name="items[${i}][unit_id]" class="w-full rounded-lg border border-slate-200 text-sm"><option value="">—</option>${ALL_UNITS.map(u => `<option value="${u.id}" ${String(u.id) === String(data.unit_id) ? 'selected' : ''}>${escapeHtml(u.label)}</option>`).join('')}</select></td>
        <td class="py-2"><button type="button" onclick="this.closest('tr').remove()" class="text-slate-400 hover:text-red-600">✕</button></td>`;
    tbody.appendChild(tr);
}
if (EXISTING.length) { EXISTING.forEach(addRow); } else { addRow(); }
</script>
@endsection
