@extends('layouts.app')

@section('title', __('Supplier delivery performance'))

@section('content')
<div class="mb-6 flex flex-wrap items-start justify-between gap-3">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">{{ __('Supplier delivery performance') }}</h1>
        <p class="mt-1 text-sm text-slate-500">{{ __('How reliably suppliers deliver, from each purchase order\'s expected date and the goods receipts recorded against it. On time = the first delivery arrived on or before the expected date; in full = every line received at least as ordered. Needs goods receipts to be switched on in Settings.') }}</p>
    </div>
    <div class="flex items-center gap-1 text-sm">
        @foreach ($windows as $w)
            <a href="{{ route('app.reports.supplier-delivery-performance', ['months' => $w]) }}" class="rounded-lg px-3 py-1.5 font-semibold {{ $months === $w ? 'bg-brand-600 text-white' : 'border border-slate-200 text-slate-600 hover:border-slate-300' }}">{{ $w }} {{ __('mo') }}</a>
        @endforeach
    </div>
</div>

<div class="mb-6 grid gap-4 sm:grid-cols-3">
    <div class="rounded-xl border border-slate-100 bg-white p-5"><div class="text-xs text-slate-500">{{ __('Orders delivered') }}</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ $orderTotal }}</div></div>
    <div class="rounded-xl border border-slate-100 bg-white p-5"><div class="text-xs text-slate-500">{{ __('Delivered on time') }}</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ $overallOnTime !== null ? $overallOnTime.'%' : '—' }}</div></div>
    <div class="rounded-xl border border-slate-100 bg-white p-5"><div class="text-xs text-slate-500">{{ __('Received in full') }}</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ $overallInFull !== null ? $overallInFull.'%' : '—' }}</div></div>
</div>

<div class="rounded-xl border border-slate-100 bg-white">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No delivered orders with an expected date in this period.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-5 py-3 text-start font-medium">{{ __('Supplier') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Orders') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('On time') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('In full') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Avg days late') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Order value') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-5 py-2.5">{{ $r['supplier']->name }}</td>
                    <td class="px-5 py-2.5 text-end tabular-nums">{{ $r['orders'] }}</td>
                    <td class="px-5 py-2.5 text-end tabular-nums">{{ $r['on_time_pct'] }}%</td>
                    <td class="px-5 py-2.5 text-end tabular-nums">{{ $r['in_full_pct'] }}%</td>
                    <td class="px-5 py-2.5 text-end tabular-nums">{{ $r['avg_days_late'] ?? '—' }}</td>
                    <td class="px-5 py-2.5 text-end tabular-nums">{{ number_format($r['value'], 2) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
