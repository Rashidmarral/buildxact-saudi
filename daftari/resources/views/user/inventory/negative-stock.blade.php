@extends('layouts.app')

@section('title', __('Inventory Reports'))

@section('content')
@include('user.inventory.partials.tabs')

<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <p class="text-sm text-slate-500">{{ __(':n item(s) below zero', ['n' => $rows->count()]) }}</p>
    @if ($rows->isNotEmpty())
        <a href="{{ route('app.inventory.negative-stock', ['export' => 'csv']) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
    @endif
</div>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    @if ($rows->isEmpty())
        <p class="px-6 py-10 text-center text-sm text-slate-500">{{ __('No item has negative stock.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium text-start">{{ __('Item') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('SKU') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Warehouse') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Quantity') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('To bring back to zero') }}</th>
                    @if ($showCost)<th class="px-6 py-3 font-medium text-end">{{ __('Value at cost') }}</th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $r)
                    <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                        <td class="px-6 py-3 font-medium text-slate-800">{{ $r['item']->name }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ $r['item']->sku ?: '—' }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ $r['warehouse']?->name ?? '—' }}</td>
                        <td class="px-6 py-3 text-end font-semibold text-red-600">{{ rtrim(rtrim(number_format($r['qty'], 2), '0'), '.') }}</td>
                        <td class="px-6 py-3 text-end">{{ rtrim(rtrim(number_format(abs($r['qty']), 2), '0'), '.') }}</td>
                        @if ($showCost)<td class="px-6 py-3 text-end">{{ \App\Support\Money::format($r['value']) }}</td>@endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
<p class="mt-3 text-xs text-slate-400">{{ __('Fix these with a stock adjustment, or record the missing purchase bill. Value uses each item\'s purchase price.') }}</p>
@endsection
