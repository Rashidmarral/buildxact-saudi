@extends('layouts.app')

@section('title', __('Margin analysis'))

@section('content')
@php
    $groups = ['customer' => __('Customer'), 'salesperson' => __('Salesperson'), 'month' => __('Month')];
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
    @if ($tags->isNotEmpty())
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Customer tag') }}</label>
            <select name="tag" class="mt-1 rounded-lg border border-slate-200 text-sm">
                <option value="">{{ __('All') }}</option>
                @foreach ($tags as $t)<option value="{{ $t->id }}" @selected((int) $tagId === $t->id)>{{ $t->name }}</option>@endforeach
            </select>
        </div>
    @endif
    <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
    <a href="{{ route('app.reports.margin-analysis', array_merge(request()->query(), ['export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
</form>

<p class="mb-3 text-xs text-slate-500">{{ __('Margin is revenue after discounts and before VAT, less the cost recorded on each invoice line when it was sold, in the company currency. Draft, cancelled and imported invoices are not counted. Credit notes are not deducted, because they do not record the cost of goods that came back. For margin by item, see Inventory › Profitability.') }}</p>

<div class="rounded-xl border border-slate-100 bg-white">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No sales in this period.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-6 py-3 text-start font-medium">{{ $groups[$group] }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Invoices') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Revenue') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Cost') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Margin') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Margin %') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-6 py-3">{{ $r['label'] }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ $r['invoices'] }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['revenue'], 2) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['cost'], 2) }}</td>
                    <td class="px-6 py-3 text-end font-semibold tabular-nums {{ $r['margin'] < 0 ? 'text-red-600' : 'text-emerald-700' }}">{{ number_format($r['margin'], 2) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums {{ $r['margin'] < 0 ? 'text-red-600' : 'text-slate-500' }}">{{ number_format($r['margin_percent'], 1) }}%</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="border-t border-slate-200 font-semibold">
                <td class="px-6 py-3" colspan="2">{{ __('Total') }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($totals['revenue'], 2) }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($totals['cost'], 2) }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($totals['margin'], 2) }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($totals['margin_percent'], 1) }}%</td>
            </tr></tfoot>
        </table>
    @endif
</div>
@endsection
