@extends('layouts.app')

@section('title', __('Inventory Reports'))

@section('content')
@include('user.inventory.partials.tabs')

<form method="GET" class="mb-4 flex flex-wrap items-center gap-3">
    <label class="text-sm text-slate-600">{{ __('Rank items by') }}
        <select name="basis" onchange="this.form.submit()" class="ms-1 rounded-lg border border-slate-200 text-sm">
            <option value="sales" @selected($basis === 'sales')>{{ __('Sales value') }}</option>
            @if (auth()->user()->canViewCosts())<option value="stock" @selected($basis === 'stock')>{{ __('Stock value today') }}</option>@endif
        </select>
    </label>
    @if ($basis === 'sales')
        <label class="text-sm text-slate-600">{{ __('over the last') }}
            <select name="months" onchange="this.form.submit()" class="ms-1 rounded-lg border border-slate-200 text-sm">
                @foreach ([3, 6, 12, 24] as $m)<option value="{{ $m }}" @selected($months === $m)>{{ $m }} {{ __('months') }}</option>@endforeach
            </select>
        </label>
    @endif
    <a href="{{ route('app.inventory.abc', ['basis' => $basis, 'months' => $months, 'export' => 'csv']) }}" class="ms-auto rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
</form>

<p class="mb-4 text-xs text-slate-500">{{ __('Class A = the top items that make up the first 80% of the total, B = the next 15%, C = the remaining 5% (including items with no value). Sales value is net of line discounts and before VAT, and excludes draft, cancelled and imported invoices.') }}</p>

<div class="mb-6 grid gap-4 sm:grid-cols-3">
    @foreach (['A' => 'border-green-200 bg-green-50 text-green-700', 'B' => 'border-amber-200 bg-amber-50 text-amber-700', 'C' => 'border-slate-200 bg-slate-50 text-slate-600'] as $class => $cls)
        <div class="rounded-xl border p-4 {{ $cls }}">
            <div class="text-xs font-semibold uppercase">{{ __('Class :c', ['c' => $class]) }}</div>
            <div class="mt-1 text-2xl font-bold">{{ $summary[$class]['items'] }} <span class="text-sm font-medium">{{ __('item(s)') }}</span></div>
            <div class="text-sm">{{ \App\Support\Money::format($summary[$class]['value']) }} · {{ $summary[$class]['share'] }}%</div>
        </div>
    @endforeach
</div>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    @if ($rows->isEmpty())
        <p class="px-6 py-10 text-center text-sm text-slate-500">{{ __('No stock-tracked items yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="text-slate-500 border-b border-slate-100">
                <th class="px-6 py-3 font-medium text-start">{{ __('Class') }}</th>
                <th class="px-6 py-3 font-medium text-start">{{ __('Item') }}</th>
                <th class="px-6 py-3 font-medium text-start">{{ __('SKU') }}</th>
                <th class="px-6 py-3 font-medium text-end">{{ __('Value') }}</th>
                <th class="px-6 py-3 font-medium text-end">{{ __('Share') }}</th>
                <th class="px-6 py-3 font-medium text-end">{{ __('Cumulative') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                    <td class="px-6 py-3"><span class="rounded-full px-2 py-0.5 text-xs font-bold {{ ['A' => 'bg-green-100 text-green-700', 'B' => 'bg-amber-100 text-amber-700', 'C' => 'bg-slate-100 text-slate-500'][$r['class']] }}">{{ $r['class'] }}</span></td>
                    <td class="px-6 py-3 font-medium text-slate-800">{{ $r['item']->name }}</td>
                    <td class="px-6 py-3 text-slate-500">{{ $r['item']->sku ?: '—' }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ \App\Support\Money::format($r['value']) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ $r['share'] }}%</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ $r['cumulative'] }}%</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
