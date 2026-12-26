@extends('layouts.app')

@section('title', __('Sales targets'))

@section('content')
<div class="mb-6 flex flex-wrap items-end justify-between gap-3">
    <form method="GET" class="flex flex-wrap items-end gap-3 rounded-xl border border-slate-100 bg-white p-4">
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Year') }}</label>
            <input type="number" name="year" min="2000" max="2100" value="{{ $year }}" class="mt-1 w-24 rounded-lg border border-slate-200 text-sm">
        </div>
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Period') }}</label>
            <select name="period" class="mt-1 rounded-lg border border-slate-200 text-sm">
                <option value="year" @selected($period === 'year')>{{ __('Whole year') }}</option>
                @foreach (range(1, 4) as $q)<option value="q{{ $q }}" @selected($period === 'q'.$q)>{{ __('Quarter :n', ['n' => $q]) }}</option>@endforeach
                @foreach (range(1, 12) as $m)<option value="m{{ $m }}" @selected($period === 'm'.$m)>{{ \Illuminate\Support\Carbon::create(2000, $m, 1)->translatedFormat('F') }}</option>@endforeach
            </select>
        </div>
        <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
    </form>
    <a href="{{ route('app.salespersons.targets.edit', ['year' => $year]) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Set targets') }}</a>
</div>

<p class="mb-3 text-xs text-slate-500">{{ __('Actual sales are net of discount and before VAT, less credit notes issued in the period. Draft, cancelled and imported invoices are not counted. Showing :from to :to.', ['from' => $from->toDateString(), 'to' => $to->toDateString()]) }}</p>

<div class="rounded-xl border border-slate-100 bg-white">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No targets or sales in this period. Use "Set targets" to enter monthly targets.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-6 py-3 text-start font-medium">{{ __('Salesperson') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Target') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Actual') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Difference') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Achieved') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-6 py-3">{{ $r['person']->name }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['target'], 2) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['actual'], 2) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums {{ $r['gap'] >= 0 ? 'text-green-600' : 'text-red-600' }}">{{ number_format($r['gap'], 2) }}</td>
                    <td class="px-6 py-3 text-end">
                        @if ($r['pct'] === null)
                            <span class="text-slate-400">—</span>
                        @else
                            <span class="font-semibold tabular-nums {{ $r['pct'] >= 100 ? 'text-green-600' : ($r['pct'] >= 70 ? 'text-amber-600' : 'text-red-600') }}">{{ $r['pct'] }}%</span>
                            <div class="mt-1 ms-auto h-1.5 w-28 overflow-hidden rounded-full bg-slate-100"><div class="h-full rounded-full {{ $r['pct'] >= 100 ? 'bg-green-500' : ($r['pct'] >= 70 ? 'bg-amber-500' : 'bg-red-500') }}" style="width: {{ min(100, $r['pct']) }}%"></div></div>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="font-semibold">
                <td class="px-6 py-3">{{ __('Total') }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($totalTarget, 2) }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($totalActual, 2) }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($totalActual - $totalTarget, 2) }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ $totalPct === null ? '—' : $totalPct.'%' }}</td>
            </tr></tfoot>
        </table>
    @endif
</div>
@endsection
