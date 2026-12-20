@extends('layouts.app')

@section('title', __('Sales analysis'))

@section('content')
@php
    $groups = ['customer' => __('Customer'), 'item' => __('Item'), 'category' => __('Item category'), 'salesperson' => __('Salesperson'), 'month' => __('Month')];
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
    <a href="{{ route('app.reports.sales-analysis', array_merge(request()->query(), ['export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
</form>

<p class="mb-3 text-xs text-slate-500">{{ __('Net sales are after discounts and before VAT, in the company currency. Draft, cancelled and imported invoices are not counted.') }}
    {{ $byItem ? __('Credit notes are not netted off in the item views.') : __('Credit notes issued in the period are netted off.') }}</p>

<div class="rounded-xl border border-slate-100 bg-white">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No sales in this period.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-6 py-3 text-start font-medium">{{ $groups[$group] }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Invoices') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Sales') }}</th>
                @unless ($byItem)<th class="px-6 py-3 text-end font-medium">{{ __('Credit notes') }}</th>@endunless
                <th class="px-6 py-3 text-end font-medium">{{ __('Net sales') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Share') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-6 py-3">{{ $r['label'] }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ $r['count'] }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['sales'], 2) }}</td>
                    @unless ($byItem)<td class="px-6 py-3 text-end tabular-nums text-red-600">{{ $r['credits'] > 0 ? '-'.number_format($r['credits'], 2) : '0.00' }}</td>@endunless
                    <td class="px-6 py-3 text-end font-semibold tabular-nums">{{ number_format($r['net'], 2) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums text-slate-500">{{ $r['share'] }}%</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="border-t border-slate-200 font-semibold">
                <td class="px-6 py-3" colspan="{{ $byItem ? 3 : 4 }}">{{ __('Total') }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($total, 2) }}</td>
                <td></td>
            </tr></tfoot>
        </table>
    @endif
</div>
@endsection
