@extends('layouts.app')

@section('title', __('Cash Flow Forecast'))

@section('content')
@php($fmt = fn ($v) => number_format((float) $v, 2))
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <p class="text-sm text-slate-500">{{ __('Where your cash is heading: bank and cash balances today, plus open invoices and bills on their due dates and every scheduled recurring invoice, bill and expense. Overdue items are counted in the first week. Payroll and tax payments are not predicted.') }}</p>
    <form method="GET" class="flex items-center gap-2 text-sm">
        <label class="text-slate-500">{{ __('Horizon') }}</label>
        <select name="weeks" onchange="this.form.submit()" class="rounded-lg border border-slate-200 text-sm">
            @foreach ([4 => __('4 weeks'), 8 => __('8 weeks'), 13 => __('13 weeks'), 26 => __('26 weeks')] as $w => $l)<option value="{{ $w }}" @selected($weeks === $w)>{{ $l }}</option>@endforeach
        </select>
    </form>
</div>

@if ($forecast['firstNegative'] !== null)
    @php($neg = $forecast['weeks'][$forecast['firstNegative']])
    <div class="mb-6 rounded-xl border border-red-200 bg-red-50 px-5 py-4 text-sm text-red-800">
        <strong>{{ __('Cash is projected to run out') }}</strong> —
        {{ __('the balance goes negative in the week of :date (:balance :currency).', ['date' => $neg['from']->format('Y-m-d'), 'balance' => $fmt($neg['closing']), 'currency' => $currency]) }}
    </div>
@endif

<div class="grid sm:grid-cols-3 gap-4 mb-6">
    <div class="bg-white rounded-xl border border-slate-100 p-4"><p class="text-xs text-slate-500">{{ __('Cash today') }}</p><p class="text-lg font-semibold">{{ $fmt($forecast['opening']) }} {{ $currency }}</p></div>
    <div class="bg-white rounded-xl border border-slate-100 p-4"><p class="text-xs text-slate-500">{{ __('Lowest point') }}</p><p class="text-lg font-semibold {{ $forecast['lowest']['balance'] < 0 ? 'text-red-600' : '' }}">{{ $fmt($forecast['lowest']['balance']) }} {{ $currency }}</p></div>
    <div class="bg-white rounded-xl border border-slate-100 p-4"><p class="text-xs text-slate-500">{{ __('Projected at end') }}</p><p class="text-lg font-semibold {{ $forecast['closing'] < 0 ? 'text-red-600' : '' }}">{{ $fmt($forecast['closing']) }} {{ $currency }}</p></div>
</div>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    <table class="w-full text-sm">
        <thead><tr class="text-left text-slate-500 border-b border-slate-100">
            <th class="px-6 py-3 font-medium">{{ __('Week of') }}</th>
            <th class="px-6 py-3 font-medium text-end">{{ __('Cash in') }}</th>
            <th class="px-6 py-3 font-medium text-end">{{ __('Cash out') }}</th>
            <th class="px-6 py-3 font-medium text-end">{{ __('Net') }}</th>
            <th class="px-6 py-3 font-medium text-end">{{ __('Closing balance') }}</th>
        </tr></thead>
        <tbody>
        @foreach ($forecast['weeks'] as $i => $w)
            <tr class="border-b border-slate-50 align-top">
                <td class="px-6 py-3 whitespace-nowrap">{{ $w['from']->format('Y-m-d') }}@if ($i === 0)<span class="block text-xs text-slate-400">{{ __('incl. overdue') }}</span>@endif</td>
                <td class="px-6 py-3 text-end text-emerald-700">
                    @if ($w['items']['in'])<details><summary class="cursor-pointer list-none">{{ $fmt($w['inflow']) }}</summary><ul class="mt-1 text-xs text-slate-500 text-start space-y-0.5">@foreach ($w['items']['in'] as $it)<li>{{ $it['label'] }} · {{ $fmt($it['amount']) }}</li>@endforeach</ul></details>@else — @endif
                </td>
                <td class="px-6 py-3 text-end text-red-600">
                    @if ($w['items']['out'])<details><summary class="cursor-pointer list-none">{{ $fmt($w['outflow']) }}</summary><ul class="mt-1 text-xs text-slate-500 text-start space-y-0.5">@foreach ($w['items']['out'] as $it)<li>{{ $it['label'] }} · {{ $fmt($it['amount']) }}</li>@endforeach</ul></details>@else — @endif
                </td>
                <td class="px-6 py-3 text-end">{{ $fmt($w['net']) }}</td>
                <td class="px-6 py-3 text-end font-semibold {{ $w['closing'] < 0 ? 'text-red-600' : '' }}">{{ $fmt($w['closing']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endsection
