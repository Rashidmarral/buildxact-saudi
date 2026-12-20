@extends('layouts.app')

@section('title', __('Stock card'))

@php
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.') ?: '0';
@endphp

@section('content')
@include('user.inventory.partials.tabs')

<form method="GET" class="mb-5 grid gap-3 rounded-xl border border-slate-100 bg-white p-4 sm:grid-cols-2 lg:grid-cols-5">
    <div class="lg:col-span-2">
        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Item') }}</label>
        <select name="item_id" data-searchable class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            <option value="">{{ __('Choose an item…') }}</option>
            @foreach ($items as $i)
                <option value="{{ $i->id }}" @selected($item?->id === $i->id)>{{ $i->name }}@if ($i->sku) — {{ $i->sku }}@endif</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Warehouse') }}</label>
        <select name="warehouse_id" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            <option value="">{{ __('All warehouses') }}</option>
            @foreach ($warehouses as $w)
                <option value="{{ $w->id }}" @selected($warehouseId === $w->id)>{{ $w->name }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('From') }}</label>
        <input type="date" name="from" value="{{ $from->format('Y-m-d') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
    </div>
    <div>
        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('To') }}</label>
        <input type="date" name="to" value="{{ $to->format('Y-m-d') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
    </div>
    <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-5">
        <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Show') }}</button>
        @if ($item && $rows->isNotEmpty())
            <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
        @endif
    </div>
</form>

@if (! $item)
    <div class="rounded-xl border border-slate-100 bg-white px-6 py-10 text-center text-sm text-slate-500">
        {{ __('Choose an item to see every movement of its stock, with a running balance.') }}
    </div>
@else
    <div class="mb-4 grid gap-3 sm:grid-cols-3">
        <div class="rounded-xl border border-slate-100 bg-white p-4">
            <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Opening balance') }}</p>
            <p class="mt-1 text-xl font-bold text-slate-900">{{ $fmt($opening) }}</p>
        </div>
        <div class="rounded-xl border border-slate-100 bg-white p-4">
            <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Movements in period') }}</p>
            <p class="mt-1 text-xl font-bold text-slate-900">{{ $rows->count() }}</p>
        </div>
        <div class="rounded-xl border border-slate-100 bg-white p-4">
            <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Closing balance') }}</p>
            <p class="mt-1 text-xl font-bold {{ $closing < 0 ? 'text-red-600' : 'text-slate-900' }}">{{ $fmt($closing) }}</p>
        </div>
    </div>

    <div class="overflow-x-auto rounded-xl border border-slate-100 bg-white">
        @if ($rows->isEmpty())
            <p class="px-6 py-10 text-center text-sm text-slate-500">{{ __('No stock movements for this item in the chosen period.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-slate-100 text-slate-500">
                        <th class="px-4 py-3 text-start font-medium">{{ __('Date') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('Type') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('Reference') }}</th>
                        <th class="px-4 py-3 text-start font-medium">{{ __('Warehouse') }}</th>
                        <th class="px-4 py-3 text-end font-medium">{{ __('In') }}</th>
                        <th class="px-4 py-3 text-end font-medium">{{ __('Out') }}</th>
                        <th class="px-4 py-3 text-end font-medium">{{ __('Balance') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="border-b border-slate-50 bg-slate-50/60 text-slate-500">
                        <td class="px-4 py-2" colspan="6">{{ __('Opening balance') }}</td>
                        <td class="px-4 py-2 text-end font-semibold">{{ $fmt($opening) }}</td>
                    </tr>
                    @foreach ($rows as $r)
                        <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                            <td class="whitespace-nowrap px-4 py-2.5 text-slate-600">{{ $r['date']->format('Y-m-d H:i') }}</td>
                            <td class="px-4 py-2.5 font-medium text-slate-800">{{ __($r['type']) }}</td>
                            <td class="px-4 py-2.5">
                                @if ($r['url'])
                                    <a href="{{ $r['url'] }}" class="font-semibold text-brand-700 hover:underline">{{ $r['reference'] }}</a>
                                @else
                                    <span class="text-slate-500">{{ $r['reference'] ?: '—' }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-slate-500">{{ $r['warehouse'] ?? '—' }}</td>
                            <td class="px-4 py-2.5 text-end text-emerald-600">{{ $r['in'] ? $fmt($r['in']) : '' }}</td>
                            <td class="px-4 py-2.5 text-end text-red-600">{{ $r['out'] ? $fmt($r['out']) : '' }}</td>
                            <td class="px-4 py-2.5 text-end font-semibold {{ $r['balance'] < 0 ? 'text-red-600' : 'text-slate-800' }}">{{ $fmt($r['balance']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    <p class="mt-3 text-xs text-slate-400">
        @if ($trackedSince)
            {{ __('Movements are recorded from :date. Anything on hand before then is included in the opening balance.', ['date' => $trackedSince->format('Y-m-d')]) }}
        @else
            {{ __('No movement has been recorded for this item yet. Stock on hand today is shown as the opening balance.') }}
        @endif
    </p>
@endif
@endsection
