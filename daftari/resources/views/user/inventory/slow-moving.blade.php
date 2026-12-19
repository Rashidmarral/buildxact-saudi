@extends('layouts.app')

@section('title', __('Inventory Reports'))

@section('content')
@include('user.inventory.partials.tabs')

<form method="GET" class="mb-4 flex flex-wrap items-center gap-3">
    <label class="text-sm text-slate-600">{{ __('Not sold in the last') }}
        <select name="days" onchange="this.form.submit()" class="ms-1 rounded-lg border border-slate-200 text-sm">
            @foreach ([30, 60, 90, 180, 365] as $d)<option value="{{ $d }}" @selected($days === $d)>{{ $d }} {{ __('days') }}</option>@endforeach
        </select>
    </label>
    <p class="text-sm text-slate-500">{{ __(':n item(s) — :value tied up in stock', ['n' => $rows->count(), 'value' => \App\Support\Money::format($totalValue)]) }}</p>
</form>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    @if ($rows->isEmpty())
        <p class="px-6 py-10 text-center text-sm text-slate-500">{{ __('Nothing is sitting unsold for that long.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium text-start">{{ __('Item') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('SKU') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Qty on hand') }}</th>
                    @if ($showCost)<th class="px-6 py-3 font-medium text-end">{{ __('Value at cost') }}</th>@endif
                    <th class="px-6 py-3 font-medium text-start">{{ __('Last sold') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Days since') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $r)
                    <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                        <td class="px-6 py-3 font-medium text-slate-800">{{ $r['item']->name }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ $r['item']->sku ?: '—' }}</td>
                        <td class="px-6 py-3 text-end">{{ rtrim(rtrim(number_format($r['qty'], 2), '0'), '.') }}</td>
                        @if ($showCost)<td class="px-6 py-3 text-end">{{ \App\Support\Money::format($r['value']) }}</td>@endif
                        <td class="px-6 py-3 text-slate-500">{{ $r['last_sold']?->format('Y-m-d') ?? __('Never sold') }}</td>
                        <td class="px-6 py-3 text-end">{{ $r['days'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
<p class="mt-3 text-xs text-slate-400">{{ __('"Sold" counts invoiced lines (not draft or cancelled) and completed POS sales. Items created inside the period are left out. Value uses each item\'s purchase price.') }}</p>
@endsection
