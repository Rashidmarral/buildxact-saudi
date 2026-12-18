@extends('layouts.app')

@section('title', __('Edit selected items'))

@section('content')
@php
    $input = 'mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 text-sm';
    $r = fn ($k) => old($k, $rule[$k] ?? '');
    $labels = ['category' => __('Category'), 'vat_rate' => __('VAT rate (%)'), 'reorder_point' => __('Reorder point'), 'is_active' => __('Status')];
    $show = function ($field, $v) {
        return $field === 'is_active' ? ($v ? __('Active') : __('Inactive')) : ($v === null || $v === '' ? '—' : $v);
    };
@endphp
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Edit selected items') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __(':n selected item(s). Leave a field blank to keep each item\'s current value. You see the old and new values before anything is saved.', ['n' => count($ids)]) }}</p>
</div>
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

<form method="POST" action="{{ route('app.items.bulk-edit') }}" class="bg-white rounded-xl border border-slate-100 p-6 mb-6">
    @csrf
    <input type="hidden" name="stage" value="preview">
    @foreach ($ids as $id)<input type="hidden" name="ids[]" value="{{ $id }}">@endforeach
    <div class="grid sm:grid-cols-4 gap-5">
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Category') }}</label>
            <input type="text" name="category" maxlength="100" list="bulk-categories" value="{{ $r('category') }}" class="{{ $input }}">
            <datalist id="bulk-categories">@foreach (\App\Models\Item::categoryNames() as $c)<option value="{{ $c }}">@endforeach</datalist></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('VAT rate (%)') }}</label>
            <input type="number" min="0" max="100" step="0.01" name="vat_rate" value="{{ $r('vat_rate') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Reorder point') }}</label>
            <input type="number" min="0" step="0.01" name="reorder_point" value="{{ $r('reorder_point') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Status') }}</label>
            <select name="is_active" class="{{ $input }}">
                <option value="">{{ __('Keep as is') }}</option>
                <option value="1" @selected((string) $r('is_active') === '1')>{{ __('Active') }}</option>
                <option value="0" @selected((string) $r('is_active') === '0')>{{ __('Inactive') }}</option>
            </select></div>
    </div>
    <p class="text-xs text-slate-400 mt-3">{{ __('The reorder point only applies to items that track inventory. Prices are changed with "Update prices".') }}</p>
    <div class="mt-4 flex gap-3">
        <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Preview changes') }}</button>
        <a href="{{ route('app.items.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600">{{ __('Cancel') }}</a>
    </div>
</form>

@if ($rows)
    @php $changing = $rows->where('skip', false)->count(); @endphp
    <div class="bg-white rounded-xl border border-slate-100 mb-4">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-6 py-3 font-medium">{{ __('Item') }}</th>
                @foreach ($rule as $field => $v)<th class="px-6 py-3 font-medium">{{ $labels[$field] }}</th>@endforeach
                <th class="px-6 py-3 font-medium">{{ __('Note') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $row)
                <tr class="border-b border-slate-50 last:border-0 {{ $row['skip'] ? 'text-slate-400' : '' }}">
                    <td class="px-6 py-3">{{ $row['item']->name }}</td>
                    @foreach ($rule as $field => $v)
                        @php $c = $row['changes'][$field] ?? null; @endphp
                        <td class="px-6 py-3">@if ($c){{ $show($field, $c['old']) }} → <span class="font-semibold {{ $row['skip'] ? '' : 'text-slate-900' }}">{{ $show($field, $c['new']) }}</span>@else<span class="text-xs">{{ __('Does not apply') }}</span>@endif</td>
                    @endforeach
                    <td class="px-6 py-3 text-xs">{{ $row['skip'] ? __('Unchanged') : '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @if ($changing > 0)
        <form method="POST" action="{{ route('app.items.bulk-edit') }}" data-confirm="{{ __('Apply these changes to :n item(s)?', ['n' => $changing]) }}">
            @csrf
            <input type="hidden" name="stage" value="apply">
            @foreach ($ids as $id)<input type="hidden" name="ids[]" value="{{ $id }}">@endforeach
            @foreach ($rule as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ is_bool($v) ? (int) $v : $v }}">@endforeach
            <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Apply to :n item(s)', ['n' => $changing]) }}</button>
        </form>
    @else
        <p class="text-sm text-slate-500">{{ __('Nothing would change with these values.') }}</p>
    @endif
@endif
@endsection
