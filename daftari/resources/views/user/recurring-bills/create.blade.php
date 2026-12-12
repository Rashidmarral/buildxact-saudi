@extends('layouts.app')

@section('title', __('New Recurring Bill'))

@section('content')
@php
    $input = 'mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 text-sm';
    $rows = old('items', [['description' => '', 'quantity' => 1, 'unit_price' => '', 'vat_rate' => $defaultVat, 'account_id' => '']]);
@endphp
<div class="mb-6"><h1 class="text-2xl font-bold text-slate-900">{{ __('New recurring bill') }}</h1></div>
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"><ul class="list-disc ps-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
<form method="POST" action="{{ route('app.recurring-bills.store') }}" class="space-y-6">
    @csrf
    <div class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-3 gap-5">
        <div class="sm:col-span-2"><label class="block text-sm font-medium text-slate-700">{{ __('Title') }}</label><input name="title" required value="{{ old('title') }}" placeholder="{{ __('e.g. Office rent') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Supplier') }}</label>
            <select name="supplier_id" required class="{{ $input }}" data-searchable><option value="">—</option>@foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected((string) old('supplier_id') === (string) $s->id)>{{ $s->name }}</option>@endforeach</select></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Frequency') }}</label>
            <select name="frequency" class="{{ $input }}">@foreach (['weekly' => __('Weekly'), 'monthly' => __('Monthly'), 'quarterly' => __('Quarterly'), 'yearly' => __('Yearly')] as $v => $l)<option value="{{ $v }}" @selected(old('frequency', 'monthly') === $v)>{{ $l }}</option>@endforeach</select></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('First bill date') }}</label><input type="date" name="start_date" required value="{{ old('start_date', now()->toDateString()) }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('End date') }} <span class="text-slate-400">({{ __('optional') }})</span></label><input type="date" name="end_date" value="{{ old('end_date') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Payment due after (days)') }}</label><input type="number" min="0" max="365" name="due_days" value="{{ old('due_days', 30) }}" required class="{{ $input }}"></div>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <div class="flex items-center justify-between mb-3"><h3 class="font-semibold text-slate-900">{{ __('Bill lines') }}</h3>
            <button type="button" id="add-line" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600">{{ __('+ Add line') }}</button></div>
        <div id="lines" class="space-y-3">
            @foreach ($rows as $i => $row)
                <div class="grid sm:grid-cols-12 gap-2 line-row">
                    <input name="items[{{ $i }}][description]" required value="{{ $row['description'] ?? '' }}" placeholder="{{ __('Description') }}" class="sm:col-span-4 {{ $input }}">
                    <input type="number" step="0.01" min="0.01" name="items[{{ $i }}][quantity]" required value="{{ $row['quantity'] ?? 1 }}" class="sm:col-span-1 {{ $input }}">
                    <input type="number" step="0.01" min="0" name="items[{{ $i }}][unit_price]" required value="{{ $row['unit_price'] ?? '' }}" placeholder="{{ __('Price') }}" class="sm:col-span-2 {{ $input }}">
                    <input type="number" step="0.01" min="0" max="100" name="items[{{ $i }}][vat_rate]" value="{{ $row['vat_rate'] ?? $defaultVat }}" class="sm:col-span-1 {{ $input }}">
                    <select name="items[{{ $i }}][account_id]" class="sm:col-span-4 {{ $input }}"><option value="">{{ __('Default expense account') }}</option>@foreach ($accounts as $a)<option value="{{ $a->id }}" @selected((string) ($row['account_id'] ?? '') === (string) $a->id)>{{ $a->code }} — {{ $a->name }}</option>@endforeach</select>
                </div>
            @endforeach
        </div>
    </div>
    <div class="flex gap-3">
        <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save') }}</button>
        <a href="{{ route('app.recurring-bills.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600">{{ __('Back') }}</a>
    </div>
</form>
<script>
    document.getElementById('add-line').addEventListener('click', () => {
        const box = document.getElementById('lines');
        const rows = box.querySelectorAll('.line-row');
        const clone = rows[rows.length - 1].cloneNode(true);
        const n = rows.length;
        clone.querySelectorAll('input, select').forEach((el) => {
            el.name = el.name.replace(/items\[\d+\]/, 'items[' + n + ']');
            if (el.tagName === 'INPUT') { el.value = el.name.endsWith('[quantity]') ? 1 : (el.name.endsWith('[vat_rate]') ? el.value : ''); } else { el.selectedIndex = 0; }
        });
        box.appendChild(clone);
    });
</script>
@endsection
