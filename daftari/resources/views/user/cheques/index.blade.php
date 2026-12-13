@extends('layouts.app')

@section('title', __('Cheque register'))

@section('content')
@php
    $badge = [
        'upcoming' => 'bg-slate-100 text-slate-600',
        'due' => 'bg-amber-100 text-amber-700',
        'cleared' => 'bg-emerald-100 text-emerald-700',
        'bounced' => 'bg-red-100 text-red-700',
        'void' => 'bg-slate-100 text-slate-400',
    ];
    $label = ['upcoming' => __('Post-dated'), 'due' => __('Due'), 'cleared' => __('Cleared'), 'bounced' => __('Bounced'), 'void' => __('Void')];
@endphp
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('Cheque register') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Every cheque you received or wrote, with what is still outstanding, what is due, and what cleared or bounced.') }}</p>
    </div>
</div>

<div class="grid gap-4 sm:grid-cols-3 mb-6">
    <div class="rounded-xl border border-slate-100 bg-white p-4">
        <div class="text-xs text-slate-500">{{ __('Cheques to collect') }}</div>
        <div class="mt-1 text-xl font-bold text-emerald-700">{{ number_format($receivable, 2) }}</div>
    </div>
    <div class="rounded-xl border border-slate-100 bg-white p-4">
        <div class="text-xs text-slate-500">{{ __('Cheques to pay out') }}</div>
        <div class="mt-1 text-xl font-bold text-slate-900">{{ number_format($payable, 2) }}</div>
    </div>
    <div class="rounded-xl border border-slate-100 bg-white p-4">
        <div class="text-xs text-slate-500">{{ __('Due today or overdue') }}</div>
        <div class="mt-1 text-xl font-bold text-amber-700">{{ $dueCount }}</div>
    </div>
</div>

<form method="GET" class="flex flex-wrap gap-2 mb-4">
    <select name="direction" class="rounded-lg border border-slate-200 text-sm">
        <option value="all" @selected($direction === 'all')>{{ __('Received and written') }}</option>
        <option value="in" @selected($direction === 'in')>{{ __('Received (money in)') }}</option>
        <option value="out" @selected($direction === 'out')>{{ __('Written (money out)') }}</option>
    </select>
    <select name="status" class="rounded-lg border border-slate-200 text-sm">
        <option value="outstanding" @selected($status === 'outstanding')>{{ __('Outstanding') }}</option>
        <option value="due" @selected($status === 'due')>{{ __('Due or overdue') }}</option>
        <option value="cleared" @selected($status === 'cleared')>{{ __('Cleared') }}</option>
        <option value="bounced" @selected($status === 'bounced')>{{ __('Bounced') }}</option>
        <option value="all" @selected($status === 'all')>{{ __('All') }}</option>
    </select>
    <input type="text" name="q" value="{{ $q }}" placeholder="{{ __('Cheque or voucher number') }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
    <button class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Filter') }}</button>
</form>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-slate-500 border-b border-slate-100 bg-slate-50/60">
                <th class="py-3 px-4 font-medium text-start">{{ __('Cheque date') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Cheque no.') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Direction') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Party') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Voucher') }}</th>
                <th class="py-3 px-4 font-medium text-end">{{ __('Amount') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Status') }}</th>
                <th class="py-3 px-4"></th>
            </tr>
        </thead>
        <tbody>
        @forelse ($rows as $r)
            @php($v = $r['voucher'])
            <tr class="border-b border-slate-50">
                <td class="py-3 px-4">{{ $v->cheque_date?->format('Y-m-d') }}</td>
                <td class="py-3 px-4 font-medium">{{ $v->cheque_number }}</td>
                <td class="py-3 px-4">{{ $r['direction'] === 'in' ? __('Received') : __('Written') }}</td>
                <td class="py-3 px-4">{{ $r['party'] ?? '—' }}</td>
                <td class="py-3 px-4">
                    <a class="text-brand-600 hover:underline" href="{{ route($r['direction'] === 'in' ? 'app.receipt-vouchers.show' : 'app.payment-vouchers.show', $v) }}">{{ $v->voucher_number }}</a>
                </td>
                <td class="py-3 px-4 text-end tabular-nums">{{ number_format($r['amount'], 2) }}</td>
                <td class="py-3 px-4"><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $badge[$r['state']] }}">{{ $label[$r['state']] }}</span></td>
                <td class="py-3 px-4 text-end whitespace-nowrap">
                    @if (in_array($r['state'], ['upcoming', 'due'], true))
                        <form method="POST" action="{{ route('app.cheques.clear', [$r['direction'], $v->id]) }}" class="inline" data-confirm="{{ __('Mark this cheque as cleared by the bank today?') }}">
                            @csrf
                            <button class="rounded-lg bg-emerald-600 px-3 py-1 text-xs font-semibold text-white hover:bg-emerald-700">{{ __('Clear') }}</button>
                        </form>
                        <form method="POST" action="{{ route('app.cheques.bounce', [$r['direction'], $v->id]) }}" class="inline" data-confirm="{{ __('Mark this cheque as bounced? The voucher will be voided and the invoice or bill balance reopened.') }}">
                            @csrf
                            <button class="rounded-lg border border-red-200 px-3 py-1 text-xs font-semibold text-red-600 hover:bg-red-50">{{ __('Bounce') }}</button>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="py-10 text-center text-slate-400">{{ __('No cheques match.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
