@extends('layouts.app')

@section('title', __('Inventory Reports'))

@section('content')
@include('user.inventory.partials.tabs')

@php
    $labels = ['low' => __('Low cover'), 'healthy' => __('Healthy'), 'over' => __('Over-stocked'), 'none' => __('No sales')];
    $chips = ['low' => 'border-red-200 bg-red-50 text-red-700', 'healthy' => 'border-green-200 bg-green-50 text-green-700', 'over' => 'border-amber-200 bg-amber-50 text-amber-700', 'none' => 'border-slate-200 bg-slate-50 text-slate-600'];
@endphp

<form method="GET" class="mb-4 flex flex-wrap items-center gap-3">
    <label class="text-sm text-slate-600">{{ __('Sales over the last') }}
        <select name="months" onchange="this.form.submit()" class="ms-1 rounded-lg border border-slate-200 text-sm">
            @foreach ([3, 6, 12] as $m)<option value="{{ $m }}" @selected($months === $m)>{{ $m }} {{ __('months') }}</option>@endforeach
        </select>
    </label>
    @if ($status)<input type="hidden" name="status" value="{{ $status }}">@endif
    <a href="{{ route('app.inventory.turnover', array_filter(['months' => $months, 'status' => $status, 'export' => 'csv'])) }}" class="ms-auto rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
</form>

<p class="mb-4 text-xs text-slate-500">{{ __('Days of cover = stock on hand ÷ average units sold per day. Turns per year = units sold per year ÷ stock on hand. Today\'s stock (all warehouses) stands in for average stock, so use turnover as an indicator. Units come from invoices and POS sales, with draft, cancelled, pending-approval and imported invoices left out; returns are not deducted. Low cover is under :low days, over-stocked is over :over days.', ['low' => \App\Http\Controllers\User\InventoryTurnoverController::LOW_DAYS, 'over' => \App\Http\Controllers\User\InventoryTurnoverController::OVER_DAYS]) }}</p>

<div class="mb-6 grid gap-4 sm:grid-cols-4">
    @foreach ($labels as $key => $label)
        <a href="{{ route('app.inventory.turnover', array_filter(['months' => $months, 'status' => $status === $key ? null : $key])) }}" class="rounded-xl border p-4 {{ $chips[$key] }} {{ $status === $key ? 'ring-2 ring-brand-500' : '' }}">
            <div class="text-xs font-semibold uppercase">{{ $label }}</div>
            <div class="mt-1 text-2xl font-bold">{{ $counts[$key] }} <span class="text-sm font-medium">{{ __('item(s)') }}</span></div>
        </a>
    @endforeach
</div>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    @if ($rows->isEmpty())
        <p class="px-6 py-10 text-center text-sm text-slate-500">{{ __('No stock-tracked items match.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="text-slate-500 border-b border-slate-100">
                <th class="px-6 py-3 font-medium text-start">{{ __('Item') }}</th>
                <th class="px-6 py-3 font-medium text-start">{{ __('SKU') }}</th>
                <th class="px-6 py-3 font-medium text-end">{{ __('Units sold') }}</th>
                <th class="px-6 py-3 font-medium text-end">{{ __('On hand') }}</th>
                <th class="px-6 py-3 font-medium text-end">{{ __('Avg per day') }}</th>
                <th class="px-6 py-3 font-medium text-end">{{ __('Days of cover') }}</th>
                <th class="px-6 py-3 font-medium text-end">{{ __('Turns per year') }}</th>
                <th class="px-6 py-3 font-medium text-start">{{ __('Status') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-6 py-3 font-medium text-slate-800">{{ $r['item']->name }}</td>
                    <td class="px-6 py-3 text-slate-500">{{ $r['item']->sku ?: '—' }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ rtrim(rtrim(number_format($r['sold'], 2), '0'), '.') ?: '0' }}</td>
                    <td class="px-6 py-3 text-end tabular-nums {{ $r['on_hand'] < 0 ? 'text-red-600' : '' }}">{{ rtrim(rtrim(number_format($r['on_hand'], 2), '0'), '.') ?: '0' }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['per_day'], 2) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ $r['cover'] === null ? '—' : number_format($r['cover'], 1) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ $r['turns'] === null ? '—' : number_format($r['turns'], 2) }}</td>
                    <td class="px-6 py-3"><span class="rounded-full border px-2 py-0.5 text-xs font-semibold {{ $chips[$r['status']] }}">{{ $labels[$r['status']] }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
