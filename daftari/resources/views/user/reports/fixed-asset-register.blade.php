@extends('layouts.app')

@section('title', __('Fixed asset register'))

@section('content')
<div class="mb-6 flex flex-wrap items-start justify-between gap-3">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">{{ __('Fixed asset register') }}</h1>
        <p class="mt-1 text-sm text-slate-500">{{ __('Cost, accumulated depreciation and net book value at a date, and the depreciation still to come. Earlier dates back out depreciation and write-downs posted since; cost or life restatements posted since are not backed out.') }}</p>
    </div>
    <a href="{{ route('app.reports.fixed-asset-register', ['as_of' => $asOf->toDateString(), 'group' => $group, 'export' => 'csv']) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
</div>

<form method="GET" class="mb-6 flex flex-wrap items-end gap-3">
    <div>
        <label class="mb-1 block text-xs font-medium text-slate-500">{{ __('As of') }}</label>
        <input type="date" name="as_of" value="{{ $asOf->toDateString() }}" class="rounded-lg border border-slate-200 text-sm">
    </div>
    <div>
        <label class="mb-1 block text-xs font-medium text-slate-500">{{ __('Group by') }}</label>
        <select name="group" class="rounded-lg border border-slate-200 text-sm">
            <option value="category" @selected($group === 'category')>{{ __('Category') }}</option>
            <option value="branch" @selected($group === 'branch')>{{ __('Branch') }}</option>
            <option value="none" @selected($group === 'none')>{{ __('No grouping') }}</option>
        </select>
    </div>
    <div>
        <label class="mb-1 block text-xs font-medium text-slate-500">{{ __('Schedule months') }}</label>
        <select name="months" class="rounded-lg border border-slate-200 text-sm">
            @foreach ($horizons as $h)<option value="{{ $h }}" @selected($horizon === $h)>{{ $h }}</option>@endforeach
        </select>
    </div>
    <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
</form>

<div class="mb-6 grid gap-4 sm:grid-cols-3">
    <div class="rounded-xl border border-slate-100 bg-white p-5"><div class="text-xs text-slate-500">{{ __('Cost') }}</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($totals['cost'], 2) }}</div></div>
    <div class="rounded-xl border border-slate-100 bg-white p-5"><div class="text-xs text-slate-500">{{ __('Accumulated depreciation') }}</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($totals['accumulated'], 2) }}</div></div>
    <div class="rounded-xl border border-slate-100 bg-white p-5"><div class="text-xs text-slate-500">{{ __('Net book value') }}</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($totals['nbv'], 2) }}</div></div>
</div>

<div class="mb-8 rounded-xl border border-slate-100 bg-white">
    @if ($groups->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No assets on this date.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-5 py-3 text-start font-medium">{{ __('Asset') }}</th>
                <th class="px-5 py-3 text-start font-medium">{{ __('Acquired') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Cost') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Accumulated depreciation') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Net book value') }}</th>
            </tr></thead>
            @foreach ($groups as $name => $g)
                <tbody>
                    @if ($group !== 'none')
                        <tr class="bg-slate-50"><td colspan="5" class="px-5 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $name }}</td></tr>
                    @endif
                    @foreach ($g['rows'] as $r)
                        <tr class="border-b border-slate-50">
                            <td class="px-5 py-2.5"><a href="{{ route('app.fixed-assets.show', $r['asset']) }}" class="text-brand-700 hover:underline">{{ $r['asset']->asset_code }} · {{ $r['asset']->name }}</a>@if ($r['note']) <span class="text-xs text-slate-400">({{ $r['note'] }})</span>@endif</td>
                            <td class="px-5 py-2.5 text-slate-500">{{ $r['asset']->acquisition_date->format('Y-m-d') }}</td>
                            <td class="px-5 py-2.5 text-end tabular-nums">{{ number_format($r['cost'], 2) }}</td>
                            <td class="px-5 py-2.5 text-end tabular-nums">{{ number_format($r['accumulated'], 2) }}</td>
                            <td class="px-5 py-2.5 text-end tabular-nums">{{ number_format($r['nbv'], 2) }}</td>
                        </tr>
                    @endforeach
                    @if ($group !== 'none')
                        <tr class="border-b border-slate-100 font-semibold">
                            <td class="px-5 py-2.5" colspan="2">{{ __('Subtotal') }}</td>
                            <td class="px-5 py-2.5 text-end tabular-nums">{{ number_format($g['cost'], 2) }}</td>
                            <td class="px-5 py-2.5 text-end tabular-nums">{{ number_format($g['accumulated'], 2) }}</td>
                            <td class="px-5 py-2.5 text-end tabular-nums">{{ number_format($g['nbv'], 2) }}</td>
                        </tr>
                    @endif
                </tbody>
            @endforeach
            <tfoot><tr class="font-bold">
                <td class="px-5 py-3" colspan="2">{{ __('TOTAL') }}</td>
                <td class="px-5 py-3 text-end tabular-nums">{{ number_format($totals['cost'], 2) }}</td>
                <td class="px-5 py-3 text-end tabular-nums">{{ number_format($totals['accumulated'], 2) }}</td>
                <td class="px-5 py-3 text-end tabular-nums">{{ number_format($totals['nbv'], 2) }}</td>
            </tr></tfoot>
        </table>
    @endif
</div>

<h2 class="mb-1 text-lg font-semibold text-slate-900">{{ __('Depreciation still to come') }}</h2>
<p class="mb-3 text-sm text-slate-500">{{ __('Active assets only, starting next month, based on their current figures. Months not yet posted up to today are not included.') }}</p>
<div class="rounded-xl border border-slate-100 bg-white">
    <table class="w-full text-sm">
        <thead><tr class="border-b border-slate-100 text-slate-500">
            <th class="px-5 py-3 text-start font-medium">{{ __('Month') }}</th>
            <th class="px-5 py-3 text-end font-medium">{{ __('Depreciation') }}</th>
        </tr></thead>
        <tbody>
            @foreach ($schedule as $m)
                <tr class="border-b border-slate-50"><td class="px-5 py-2">{{ $m['month'] }}</td><td class="px-5 py-2 text-end tabular-nums">{{ number_format($m['amount'], 2) }}</td></tr>
            @endforeach
        </tbody>
        <tfoot><tr class="font-bold"><td class="px-5 py-3">{{ __('TOTAL') }}</td><td class="px-5 py-3 text-end tabular-nums">{{ number_format(collect($schedule)->sum('amount'), 2) }}</td></tr></tfoot>
    </table>
</div>
@endsection
