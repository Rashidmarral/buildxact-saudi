@extends('layouts.app')

@section('title', __('Payroll register'))

@section('content')
<form method="GET" class="mb-6 flex flex-wrap items-end gap-3 rounded-xl border border-slate-100 bg-white p-4">
    <div><label class="block text-xs font-medium text-slate-500">{{ __('From month') }}</label><input type="month" name="from" value="{{ $from->format('Y-m') }}" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <div><label class="block text-xs font-medium text-slate-500">{{ __('To month') }}</label><input type="month" name="to" value="{{ $to->format('Y-m') }}" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <div>
        <label class="block text-xs font-medium text-slate-500">{{ __('Group by') }}</label>
        <select name="group" class="mt-1 rounded-lg border border-slate-200 text-sm">
            @foreach ($groups as $v => $l)<option value="{{ $v }}" @selected($group === $v)>{{ $l }}</option>@endforeach
        </select>
    </div>
    <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
    <a href="{{ route('app.payroll-reports.register', array_merge(request()->query(), ['export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50">{{ __('Export CSV') }}</a>
</form>

<p class="mb-3 text-xs text-slate-500">{{ __('Only approved and paid payroll runs are counted. Basic and allowances are the full monthly amounts; absence is shown as a deduction.') }}</p>

<div class="overflow-x-auto rounded-xl border border-slate-100 bg-white">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No approved payroll runs in this period.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-4 py-3 text-start font-medium">{{ $groups[$group] }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Employees') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Basic') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Allowances') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Absence') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Overtime') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Bonus') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Gross') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('GOSI') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Loans') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Other') }}</th>
                <th class="px-4 py-3 text-end font-medium">{{ __('Net pay') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-4 py-3">{{ $r['label'] }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ $r['people'] }}</td>
                    @foreach (['basic', 'allowances', 'absence', 'overtime', 'bonus', 'gross', 'gosi', 'loans', 'other'] as $c)
                        <td class="px-4 py-3 text-end tabular-nums {{ $c === 'gross' ? 'font-semibold' : '' }}">{{ number_format($r[$c], 2) }}</td>
                    @endforeach
                    <td class="px-4 py-3 text-end font-semibold tabular-nums">{{ number_format($r['net'], 2) }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="border-t border-slate-200 font-semibold">
                <td class="px-4 py-3" colspan="2">{{ __('Total') }}</td>
                @foreach (['basic', 'allowances', 'absence', 'overtime', 'bonus', 'gross', 'gosi', 'loans', 'other', 'net'] as $c)
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($totals[$c], 2) }}</td>
                @endforeach
            </tr></tfoot>
        </table>
    @endif
</div>
@endsection
