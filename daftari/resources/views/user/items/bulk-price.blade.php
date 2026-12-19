@extends('layouts.app')

@section('title', __('Update prices'))

@section('content')
@php
    $input = 'mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 text-sm';
    $r = fn ($k, $d) => old($k, $rule[$k] ?? $d);
@endphp
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Update prices') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __(':n selected item(s). You see the old and new price of every item before anything is saved.', ['n' => count($ids)]) }}</p>
</div>
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

<form method="POST" action="{{ route('app.items.bulk-price') }}" class="bg-white rounded-xl border border-slate-100 p-6 mb-6">
    @csrf
    <input type="hidden" name="stage" value="preview">
    @foreach ($ids as $id)<input type="hidden" name="ids[]" value="{{ $id }}">@endforeach
    <div class="grid sm:grid-cols-4 gap-5">
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Price to change') }}</label>
            <select name="field" class="{{ $input }}">
                <option value="unit_price" @selected($r('field', 'unit_price') === 'unit_price')>{{ __('Selling price') }}</option>
                @if (auth()->user()->canViewCosts())<option value="purchase_price" @selected($r('field', 'unit_price') === 'purchase_price')>{{ __('Purchase price (cost)') }}</option>@endif
            </select></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('How') }}</label>
            <select name="mode" class="{{ $input }}">
                @foreach (['increase_percent' => __('Increase by %'), 'decrease_percent' => __('Decrease by %'), 'add_amount' => __('Add an amount'), 'subtract_amount' => __('Subtract an amount'), 'set_to' => __('Set to exactly')] as $v => $l)
                    <option value="{{ $v }}" @selected($r('mode', 'increase_percent') === $v)>{{ $l }}</option>
                @endforeach
            </select></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Value') }}</label><input type="number" step="0.01" min="0" name="value" required value="{{ $r('value', '') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Round to') }}</label>
            <select name="rounding" class="{{ $input }}">
                @foreach (['none' => __('2 decimals'), 'half' => __('Nearest 0.50'), 'whole' => __('Nearest whole number')] as $v => $l)
                    <option value="{{ $v }}" @selected($r('rounding', 'none') === $v)>{{ $l }}</option>
                @endforeach
            </select></div>
    </div>
    <p class="text-xs text-slate-400 mt-3">{{ __('Changing the purchase price changes the standard cost used for cost of goods sold. With weighted-average or FIFO costing the system updates it from bills, so change it here only if you know you need to.') }}</p>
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
                <th class="px-6 py-3 font-medium">{{ __('Item') }}</th><th class="px-6 py-3 font-medium text-end">{{ __('Old price') }}</th>
                <th class="px-6 py-3 font-medium text-end">{{ __('New price') }}</th><th class="px-6 py-3 font-medium">{{ __('Note') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $row)
                <tr class="border-b border-slate-50 last:border-0 {{ $row['skip'] ? 'text-slate-400' : '' }}">
                    <td class="px-6 py-3">{{ $row['item']->name }}</td>
                    <td class="px-6 py-3 text-end">{{ $row['old'] === null ? '—' : number_format($row['old'], 2) }}</td>
                    <td class="px-6 py-3 text-end font-semibold {{ $row['skip'] ? '' : 'text-slate-900' }}">{{ $row['new'] === null ? '—' : number_format($row['new'], 2) }}</td>
                    <td class="px-6 py-3 text-xs">{{ $row['new'] === null ? __('No price set — skipped') : ($row['skip'] ? __('Unchanged') : '') }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @if ($changing > 0)
        <form method="POST" action="{{ route('app.items.bulk-price') }}" data-confirm="{{ __('Apply these new prices to :n item(s)?', ['n' => $changing]) }}">
            @csrf
            <input type="hidden" name="stage" value="apply">
            @foreach ($ids as $id)<input type="hidden" name="ids[]" value="{{ $id }}">@endforeach
            @foreach (['field', 'mode', 'value', 'rounding'] as $k)<input type="hidden" name="{{ $k }}" value="{{ $rule[$k] }}">@endforeach
            <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Apply to :n item(s)', ['n' => $changing]) }}</button>
        </form>
    @else
        <p class="text-sm text-slate-500">{{ __('Nothing would change with this rule.') }}</p>
    @endif
@endif
@endsection
