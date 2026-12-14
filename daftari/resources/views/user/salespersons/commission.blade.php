@extends('layouts.app')

@section('title', __('Sales commission'))

@section('content')
<form method="GET" class="mb-6 flex flex-wrap items-end gap-3 rounded-xl border border-slate-100 bg-white p-4">
    <div><label class="block text-xs font-medium text-slate-500">{{ __('From') }}</label><input type="date" name="from" value="{{ $from->toDateString() }}" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <div><label class="block text-xs font-medium text-slate-500">{{ __('To') }}</label><input type="date" name="to" value="{{ $to->toDateString() }}" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <div>
        <label class="block text-xs font-medium text-slate-500">{{ __('Commission on') }}</label>
        <select name="basis" class="mt-1 rounded-lg border border-slate-200 text-sm">
            <option value="invoiced" @selected($basis === 'invoiced')>{{ __('Invoiced sales (net of credit notes)') }}</option>
            <option value="collected" @selected($basis === 'collected')>{{ __('Payments collected') }}</option>
        </select>
    </div>
    <div>
        <label class="block text-xs font-medium text-slate-500">{{ __('Salesperson') }}</label>
        <select name="salesperson_id" class="mt-1 rounded-lg border border-slate-200 text-sm">
            <option value="">{{ __('All') }}</option>
            @foreach ($people as $p)<option value="{{ $p->id }}" @selected((string) $selected === (string) $p->id)>{{ $p->name }}</option>@endforeach
        </select>
    </div>
    <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
</form>

<p class="mb-3 text-xs text-slate-500">{{ $basis === 'invoiced'
    ? __('Net sales are before VAT and after discounts. Draft, cancelled and imported invoices are not counted.')
    : __('Each payment counts for its share of the invoice before VAT. Draft, cancelled and imported invoices are not counted.') }}</p>

<div class="rounded-xl border border-slate-100 bg-white">
    @if (empty($rows))
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No commissionable sales in this period.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-6 py-3 text-start font-medium">{{ __('Salesperson') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ $basis === 'invoiced' ? __('Invoices') : __('Payments') }}</th>
                @if ($basis === 'invoiced')
                    <th class="px-6 py-3 text-end font-medium">{{ __('Net sales') }}</th>
                    <th class="px-6 py-3 text-end font-medium">{{ __('Credit notes') }}</th>
                @endif
                <th class="px-6 py-3 text-end font-medium">{{ __('Commission base') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Rate') }}</th>
                <th class="px-6 py-3 text-end font-medium">{{ __('Commission') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-6 py-3">{{ $r['person']->name }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ $r['count'] }}</td>
                    @if ($basis === 'invoiced')
                        <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['sales'], 2) }}</td>
                        <td class="px-6 py-3 text-end tabular-nums text-red-600">{{ $r['credits'] > 0 ? '-'.number_format($r['credits'], 2) : '0.00' }}</td>
                    @endif
                    <td class="px-6 py-3 text-end tabular-nums">{{ number_format($r['base'], 2) }}</td>
                    <td class="px-6 py-3 text-end tabular-nums">{{ rtrim(rtrim(number_format((float) $r['person']->commission_rate, 2), '0'), '.') }}%</td>
                    <td class="px-6 py-3 text-end font-semibold tabular-nums">{{ number_format($r['commission'], 2) }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="font-semibold">
                <td class="px-6 py-3" colspan="{{ $basis === 'invoiced' ? 4 : 2 }}">{{ __('Total') }}</td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($totalBase, 2) }}</td>
                <td></td>
                <td class="px-6 py-3 text-end tabular-nums">{{ number_format($totalCommission, 2) }}</td>
            </tr></tfoot>
        </table>
    @endif
</div>
@endsection
