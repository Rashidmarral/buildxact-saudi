@extends('layouts.app')

@section('title', __('Customer payment behaviour'))

@section('content')
<div class="mb-6 flex flex-wrap items-start justify-between gap-3">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">{{ __('Customer payment behaviour') }}</h1>
        <p class="mt-1 text-sm text-slate-500">{{ __('How long customers really take to pay, from invoice date to the last payment, and how often they pay after the due date. Use it to set credit limits and payment terms.') }}</p>
    </div>
    <div class="flex items-center gap-1 text-sm">
        @foreach ($windows as $w)
            <a href="{{ route('app.reports.customer-payment-behaviour', ['months' => $w]) }}" class="rounded-lg px-3 py-1.5 font-semibold {{ $months === $w ? 'bg-brand-600 text-white' : 'border border-slate-200 text-slate-600 hover:border-slate-300' }}">{{ trans_choice(':count month|:count months', $w, ['count' => $w]) }}</a>
        @endforeach
    </div>
</div>

<div class="mb-6 grid gap-4 sm:grid-cols-3">
    <div class="rounded-xl border border-slate-100 bg-white p-5"><div class="text-xs text-slate-500">{{ __('Average days to pay') }}</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ $overallAvg ?? '—' }}</div></div>
    <div class="rounded-xl border border-slate-100 bg-white p-5"><div class="text-xs text-slate-500">{{ __('Paid after the due date') }}</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ $overallLatePct !== null ? $overallLatePct.'%' : '—' }}</div></div>
    <div class="rounded-xl border border-slate-100 bg-white p-5"><div class="text-xs text-slate-500">{{ __('Overdue right now') }}</div><div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($overdueTotal, 2) }}</div></div>
</div>

<div class="rounded-xl border border-slate-100 bg-white">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No invoices in this period.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-5 py-3 text-start font-medium">{{ __('Customer') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Invoices') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Paid in full') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Avg days to pay') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Paid late') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Avg days late') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Overdue now') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-5 py-3">{{ $r['client']->name }}</td>
                    <td class="px-5 py-3 text-end tabular-nums">{{ $r['invoices'] }}</td>
                    <td class="px-5 py-3 text-end tabular-nums">{{ $r['paid'] }}</td>
                    <td class="px-5 py-3 text-end tabular-nums font-semibold">{{ $r['avg_days'] ?? '—' }}</td>
                    <td class="px-5 py-3 text-end tabular-nums">{{ $r['late_pct'] !== null ? $r['late_pct'].'%' : '—' }}</td>
                    <td class="px-5 py-3 text-end tabular-nums">{{ $r['avg_late_days'] ?? '—' }}</td>
                    <td class="px-5 py-3 text-end tabular-nums {{ $r['overdue'] > 0 ? 'text-red-600 font-semibold' : '' }}">{{ number_format($r['overdue'], 2) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
