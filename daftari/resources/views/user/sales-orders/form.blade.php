@extends('layouts.app')

@section('title', $order->exists ? __('Edit sales order') : __('New sales order'))

@section('content')
@php
    $rows = old('items', $order->exists ? $order->items->map(fn ($i) => ['item_id' => $i->item_id, 'description' => $i->description, 'quantity' => (float) $i->quantity, 'unit_price' => (float) $i->unit_price, 'vat_rate' => (float) $i->vat_rate])->all() : [['item_id' => '', 'description' => '', 'quantity' => 1, 'unit_price' => 0, 'vat_rate' => 15]]);
    $catalog = $items->mapWithKeys(fn ($i) => [$i->id => ['name' => $i->name, 'price' => (float) $i->unit_price, 'vat' => (float) $i->vat_rate]]);
@endphp
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif
<form method="POST" action="{{ $order->exists ? route('app.sales-orders.update', $order) : route('app.sales-orders.store') }}" class="space-y-6">
    @csrf @if ($order->exists) @method('PUT') @endif
    <div class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-4 gap-4">
        <div class="sm:col-span-2"><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Customer') }}</label>
            <select name="client_id" required class="mt-1 w-full rounded-lg border border-slate-200"><option value="">—</option>@foreach ($clients as $c)<option value="{{ $c->id }}"@if ($c->alert_note) data-alert="{{ $c->alert_note }}"@endif @selected(old('client_id', $order->client_id) == $c->id)>{{ $c->name }}</option>@endforeach</select>@include('user.partials.client-alert')</div>
        <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Order date') }}</label><input type="date" name="order_date" value="{{ old('order_date', $order->order_date?->toDateString()) }}" required class="mt-1 w-full rounded-lg border border-slate-200"></div>
        <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Expected delivery') }}</label><input type="date" name="expected_date" value="{{ old('expected_date', $order->expected_date?->toDateString()) }}" class="mt-1 w-full rounded-lg border border-slate-200"></div>
        <div class="sm:col-span-2"><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Customer PO number') }}</label><input name="customer_po" value="{{ old('customer_po', $order->customer_po) }}" maxlength="100" class="mt-1 w-full rounded-lg border border-slate-200"></div>
        <div class="sm:col-span-2"><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Notes') }}</label><input name="notes" value="{{ old('notes', $order->notes) }}" class="mt-1 w-full rounded-lg border border-slate-200"></div>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <table class="w-full text-sm" id="so-lines"><thead><tr class="text-left text-slate-500"><th class="pb-2 font-medium">{{ __('Item') }}</th><th class="pb-2 font-medium">{{ __('Description') }}</th><th class="pb-2 font-medium w-24">{{ __('Qty') }}</th><th class="pb-2 font-medium w-32">{{ __('Unit price') }}</th><th class="pb-2 font-medium w-20">{{ __('VAT %') }}</th><th></th></tr></thead><tbody></tbody></table>
        <button type="button" id="so-add" class="mt-3 text-sm font-semibold text-brand-700">{{ __('+ Add line') }}</button>
    </div>
    <button class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save') }}</button>
</form>
<script>
(function () {
    const catalog = @json($catalog), rows = @json($rows), body = document.querySelector('#so-lines tbody');
    let n = 0;
    function add(r) {
        const i = n++, tr = document.createElement('tr');
        const opts = '<option value="">{{ __('Free text') }}</option>' + Object.entries(catalog).map(([id, c]) => `<option value="${id}" ${String(r.item_id) === id ? 'selected' : ''}>${c.name.replace(/</g, '&lt;')}</option>`).join('');
        tr.innerHTML = `<td class="pr-2 py-1"><select name="items[${i}][item_id]" class="w-44 rounded-lg border border-slate-200">${opts}</select></td>
            <td class="pr-2 py-1"><input name="items[${i}][description]" required class="w-full rounded-lg border border-slate-200"></td>
            <td class="pr-2 py-1"><input type="number" step="0.001" min="0.001" name="items[${i}][quantity]" required class="w-full rounded-lg border border-slate-200"></td>
            <td class="pr-2 py-1"><input type="number" step="0.01" min="0" name="items[${i}][unit_price]" required class="w-full rounded-lg border border-slate-200"></td>
            <td class="pr-2 py-1"><input type="number" step="0.01" min="0" max="100" name="items[${i}][vat_rate]" required class="w-full rounded-lg border border-slate-200"></td>
            <td class="py-1"><button type="button" class="text-red-600 text-xs">✕</button></td>`;
        const f = n => tr.querySelector(`[name="items[${i}][${n}]"]`);
        f('description').value = r.description ?? ''; f('quantity').value = r.quantity ?? 1; f('unit_price').value = r.unit_price ?? 0; f('vat_rate').value = r.vat_rate ?? 15;
        f('item_id').addEventListener('change', e => { const c = catalog[e.target.value]; if (c) { f('description').value = c.name; f('unit_price').value = c.price; f('vat_rate').value = c.vat; } });
        tr.querySelector('button').addEventListener('click', () => { if (body.children.length > 1) tr.remove(); });
        body.appendChild(tr);
    }
    rows.forEach(add);
    document.getElementById('so-add').addEventListener('click', () => add({}));
})();
</script>
@endsection
