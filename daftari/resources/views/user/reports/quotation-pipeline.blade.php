@extends('layouts.app')

@section('title', __('Quotation pipeline'))

@section('content')
@php
    $groups = ['salesperson' => __('Salesperson'), 'customer' => __('Customer'), 'month' => __('Month')];
@endphp
<form method="GET" class="mb-6 flex flex-wrap items-end gap-3 rounded-xl border border-slate-100 bg-white p-4">
    <div><label class="block text-xs font-medium text-slate-500">{{ __('From') }}</label><input type="date" name="from" value="{{ $from->toDateString() }}" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <div><label class="block text-xs font-medium text-slate-500">{{ __('To') }}</label><input type="date" name="to" value="{{ $to->toDateString() }}" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <div>
        <label class="block text-xs font-medium text-slate-500">{{ __('Group by') }}</label>
        <select name="group" class="mt-1 rounded-lg border border-slate-200 text-sm">
            @foreach ($groups as $v => $l)<option value="{{ $v }}" @selected($group === $v)>{{ $l }}</option>@endforeach
        </select>
    </div>
    <div>
        <label class="block text-xs font-medium text-slate-500">{{ __('Document') }}</label>
        <select name="type" class="mt-1 rounded-lg border border-slate-200 text-sm">
            <option value="quotation" @selected($type === 'quotation')>{{ __('Quotations') }}</option>
            <option value="proforma" @selected($type === 'proforma')>{{ __('Proforma invoices') }}</option>
        </select>
    </div>
    <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
    <a href="{{ route('app.reports.quotation-pipeline', array_merge(request()->query(), ['export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
</form>

<p class="mb-3 text-xs text-slate-500">{{ __('Counts documents issued in the period. Drafts, ones awaiting approval and superseded revisions are not counted. Won = accepted or converted to an invoice. Win rate = won ÷ (won + rejected + expired). Values are before VAT and cover only documents in :currency; documents in another currency are counted but not valued.', ['currency' => $currency]) }}</p>

<div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
    @foreach ([
        [__('Sent'), $overall['sent'], 'border-slate-200 bg-white text-slate-800'],
        [__('Won'), $overall['won'], 'border-green-200 bg-green-50 text-green-700'],
        [__('Lost or expired'), $overall['lost'] + $overall['expired'], 'border-red-200 bg-red-50 text-red-700'],
        [__('Still open'), $overall['open'], 'border-amber-200 bg-amber-50 text-amber-700'],
    ] as [$label, $value, $cls])
        <div class="rounded-xl border p-4 {{ $cls }}"><div class="text-xs font-semibold uppercase">{{ $label }}</div><div class="mt-1 text-2xl font-bold">{{ $value }}</div></div>
    @endforeach
    <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs font-semibold uppercase text-slate-500">{{ __('Win rate') }}</div><div class="mt-1 text-2xl font-bold text-slate-800">{{ $overall['win_rate'] === null ? '—' : $overall['win_rate'].'%' }}</div></div>
    <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs font-semibold uppercase text-slate-500">{{ __('Value won') }}</div><div class="mt-1 text-2xl font-bold text-slate-800">{{ number_format($overall['value_won'], 2) }}</div></div>
    <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs font-semibold uppercase text-slate-500">{{ __('Value sent') }}</div><div class="mt-1 text-2xl font-bold text-slate-800">{{ number_format($overall['value_sent'], 2) }}</div></div>
    <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs font-semibold uppercase text-slate-500">{{ __('Avg days to accept') }}</div><div class="mt-1 text-2xl font-bold text-slate-800">{{ $overall['avg_days'] === null ? '—' : $overall['avg_days'] }}</div></div>
</div>
@if ($overall['foreign'] > 0)
    <p class="mb-3 text-xs text-amber-700">{{ trans_choice(':n document is in another currency and is counted but not valued.|:n documents are in another currency and are counted but not valued.', $overall['foreign'], ['n' => $overall['foreign']]) }}</p>
@endif

<div class="rounded-xl border border-slate-100 bg-white overflow-x-auto">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No quotations were issued in this period.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-6 py-3 text-start font-medium">{{ $groups[$group] }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Sent') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Won') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Lost') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Expired') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Open') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Win rate') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Value sent') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Value won') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Avg days to accept') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-6 py-3">{{ $r['label'] }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ $r['sent'] }}</td>
                    <td class="px-6 py-3 text-end tabular-nums text-green-700">{{ $r['won'] }}</td>
                    <td class="px-6 py-3 text-end tabular-nums text-red-600">{{ $r['lost'] }}</td>
                    <td class="px-6 py-3 text-end tabular-nums text-slate-500">{{ $r['expired'] }}</td>
                    <td class="px-6 py-3 text-end tabular-nums text-amber-700">{{ $r['open'] }}</td>
                    <td class="px-6 py-3 text-end font-semibold tabular-nums">{{ $r['win_rate'] === null ? '—' : $r['win_rate'].'%' }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['value_sent'], 2) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['value_won'], 2) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums text-slate-500">{{ $r['avg_days'] === null ? '—' : $r['avg_days'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
