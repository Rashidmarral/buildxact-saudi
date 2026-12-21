@extends('layouts.app')

@section('title', __('Inventory Reports'))

@section('content')
@include('user.inventory.partials.tabs')

<form method="GET" action="{{ route('app.inventory.valuation') }}" class="mb-4 flex flex-wrap items-end gap-3 rounded-xl border border-slate-100 bg-white p-4">
    <div>
        <label class="block text-xs font-medium text-slate-500">{{ __('Value stock as of') }}</label>
        <input type="date" name="as_of" value="{{ isset($asOf) ? $asOf->toDateString() : '' }}" max="{{ now()->toDateString() }}" class="mt-1 rounded-lg border border-slate-200 text-sm">
    </div>
    <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Show') }}</button>
    @isset($asOf)
        <a href="{{ route('app.inventory.valuation') }}" class="text-sm text-slate-500 hover:underline">{{ __('Back to today') }}</a>
    @endisset
</form>
<form method="POST" action="{{ route('app.inventory.snapshot') }}" class="mb-4">
    @csrf
    <button class="text-xs font-semibold text-brand-700 hover:underline">{{ __('Save a stock snapshot now') }}</button>
    <span class="text-xs text-slate-400">{{ __('A snapshot is also saved automatically every night. Past dates can only be valued from the day snapshots started.') }}</span>
</form>

@isset($asOf)
    @if (! $snapshotDate)
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">{{ __('No stock snapshot exists on or before :date. The app keeps only the current quantity of each item, so earlier dates cannot be rebuilt. Snapshots are saved every night from the day this was switched on.', ['date' => $asOf->toDateString()]) }}</div>
    @else
        @if (! $snapshotDate->isSameDay($asOf))
            <div class="mb-3 rounded-xl border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900">{{ __('There is no snapshot for :asof, so this shows the closest earlier one, from :snap.', ['asof' => $asOf->toDateString(), 'snap' => $snapshotDate->toDateString()]) }}</div>
        @endif
        <div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-slate-500 border-b border-slate-100">
                        <th class="px-6 py-3 font-medium">{{ __('Item') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('SKU') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Warehouse') }}</th>
                        <th class="px-6 py-3 font-medium text-right">{{ __('Qty on hand') }}</th>
                        <th class="px-6 py-3 font-medium text-right">{{ __('Cost') }}</th>
                        <th class="px-6 py-3 font-medium text-right">{{ __('Total value') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($snapRows as $r)
                        <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                            <td class="px-6 py-3 font-medium text-slate-800">{{ $r->item_name }}</td>
                            <td class="px-6 py-3 text-slate-500">{{ $r->sku ?: '—' }}</td>
                            <td class="px-6 py-3 text-slate-500">{{ $r->warehouse_name ?: '—' }}</td>
                            <td class="px-6 py-3 text-right">{{ rtrim(rtrim(number_format((float) $r->quantity, 2), '0'), '.') }}</td>
                            <td class="px-6 py-3 text-right">{{ \App\Support\Money::format((float) $r->unit_cost) }}</td>
                            <td class="px-6 py-3 text-right">{{ \App\Support\Money::format((float) $r->value) }}</td>
                        </tr>
                    @endforeach
                    <tr class="border-t border-slate-200 font-semibold text-slate-900">
                        <td class="px-6 py-3" colspan="5">{{ __('Grand total (stock list)') }}</td>
                        <td class="px-6 py-3 text-right">{{ \App\Support\Money::format($grandTotal) }}</td>
                    </tr>
                    @if ($glBalance !== null)
                        <tr class="text-slate-600">
                            <td class="px-6 py-3" colspan="5">{{ __('Inventory account in the books on :date', ['date' => $asOf->toDateString()]) }}</td>
                            <td class="px-6 py-3 text-right">{{ \App\Support\Money::format($glBalance) }}</td>
                        </tr>
                        <tr class="text-slate-600">
                            <td class="px-6 py-3" colspan="5">{{ __('Difference') }}</td>
                            <td class="px-6 py-3 text-right {{ abs($grandTotal - $glBalance) > 0.5 ? 'text-amber-700 font-semibold' : '' }}">{{ \App\Support\Money::format(round($grandTotal - $glBalance, 2)) }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>
        <p class="text-xs text-slate-400 mt-3">{{ __('The books figure comes from journal entries up to that date. A difference means stock was valued at item cost rather than what was booked, or stock moved without an entry.') }}</p>
    @endif
@else

<button type="button" onclick="location.reload()" class="w-full rounded-lg border border-slate-200 bg-white py-3 text-sm font-semibold text-slate-600 hover:border-slate-300 mb-4">{{ __('Refresh') }}</button>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-6 py-3 font-medium">{{ __('Item') }}</th>
                <th class="px-6 py-3 font-medium">{{ __('SKU') }}</th>
                <th class="px-6 py-3 font-medium">{{ __('Warehouse') }}</th>
                <th class="px-6 py-3 font-medium text-right">{{ __('Qty on hand') }}</th>
                <th class="px-6 py-3 font-medium text-right">{{ __('Avg cost') }}</th>
                <th class="px-6 py-3 font-medium text-right">{{ __('Total value') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                    <td class="px-6 py-3 font-medium text-slate-800">{{ $row['item']->name }}</td>
                    <td class="px-6 py-3 text-slate-500">{{ $row['item']->sku ?: '—' }}</td>
                    <td class="px-6 py-3 text-slate-500">{{ $row['warehouse']->name }}</td>
                    <td class="px-6 py-3 text-right">{{ rtrim(rtrim(number_format($row['quantity'], 2), '0'), '.') }}</td>
                    <td class="px-6 py-3 text-right">{{ \App\Support\Money::format($row['avg_cost']) }}</td>
                    <td class="px-6 py-3 text-right">{{ \App\Support\Money::format($row['total_value']) }}</td>
                </tr>
            @endforeach
            <tr class="border-t border-slate-200 font-semibold text-slate-900">
                <td class="px-6 py-3" colspan="5">{{ __('Grand total') }}</td>
                <td class="px-6 py-3 text-right">{{ \App\Support\Money::format($grandTotal) }}</td>
            </tr>
            @if ($glBalance !== null)
                <tr class="text-slate-600">
                    <td class="px-6 py-3" colspan="5">{{ __('Inventory account in the books on :date', ['date' => now()->toDateString()]) }}</td>
                    <td class="px-6 py-3 text-right">{{ \App\Support\Money::format($glBalance) }}</td>
                </tr>
                <tr class="text-slate-600">
                    <td class="px-6 py-3" colspan="5">{{ __('Difference') }}</td>
                    <td class="px-6 py-3 text-right {{ abs($grandTotal - $glBalance) > 0.5 ? 'text-amber-700 font-semibold' : '' }}">{{ \App\Support\Money::format(round($grandTotal - $glBalance, 2)) }}</td>
                </tr>
            @endif
        </tbody>
    </table>
</div>
@if ($glBalance !== null && abs($grandTotal - $glBalance) > 0.5)
    <div class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ __('The stock list is valued at each item\'s cost, while the books carry what was actually paid. A difference usually means purchases were made above or below an item\'s standard cost, or stock moved without a bill, invoice or adjustment.') }}</div>
@endif
<p class="text-xs text-slate-400 mt-3">
    @if ($fifo ?? false)
        {{ __('Under FIFO, the cost shown is what each item\'s unsold purchase layers cost, averaged over the units on hand.') }}
    @else
        {{ __('Average cost is the purchase price set on each item — link items to their real cost to keep this report accurate.') }}
    @endif
</p>
@endisset
@endsection
