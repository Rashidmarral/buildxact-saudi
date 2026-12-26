@extends('layouts.app')

@section('title', __('GOSI contributions'))

@section('content')
<form method="GET" class="mb-6 flex flex-wrap items-end gap-3 rounded-xl border border-slate-100 bg-white p-4">
    <div><label class="block text-xs font-medium text-slate-500">{{ __('From month') }}</label><input type="month" name="from" value="{{ $from->format('Y-m') }}" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <div><label class="block text-xs font-medium text-slate-500">{{ __('To month') }}</label><input type="month" name="to" value="{{ $to->format('Y-m') }}" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
    <a href="{{ route('app.payroll-reports.gosi', array_merge(request()->query(), ['export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50">{{ __('Export CSV') }}</a>
</form>

<p class="mb-3 text-xs text-slate-500">{{ __('Contributions from approved and paid payroll runs, split by Saudi and non-Saudi employees. The total is what is due to GOSI for the month.') }}</p>

<div class="overflow-x-auto rounded-xl border border-slate-100 bg-white">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No approved payroll runs in this period.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-slate-100 text-slate-500">
                    <th class="px-4 py-2 text-start font-medium" rowspan="2">{{ __('Month') }}</th>
                    <th class="px-4 py-2 text-center font-medium" colspan="3">{{ __('Saudi') }}</th>
                    <th class="px-4 py-2 text-center font-medium" colspan="3">{{ __('Non-Saudi') }}</th>
                    <th class="px-4 py-2 text-center font-medium" colspan="3">{{ __('Total') }}</th>
                </tr>
                <tr class="border-b border-slate-100 text-xs text-slate-500">
                    @foreach (range(1, 2) as $i)
                        <th class="px-4 py-2 text-end font-medium">{{ __('Employees') }}</th>
                        <th class="px-4 py-2 text-end font-medium">{{ __('Employee share') }}</th>
                        <th class="px-4 py-2 text-end font-medium">{{ __('Employer share') }}</th>
                    @endforeach
                    <th class="px-4 py-2 text-end font-medium">{{ __('Employee share') }}</th>
                    <th class="px-4 py-2 text-end font-medium">{{ __('Employer share') }}</th>
                    <th class="px-4 py-2 text-end font-medium">{{ __('Due to GOSI') }}</th>
                </tr>
            </thead>
            <tbody>
            @foreach ($rows as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-4 py-3">{{ $r['label'] }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ $r['saudi_people'] }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($r['saudi_employee'], 2) }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($r['saudi_employer'], 2) }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ $r['other_people'] }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($r['other_employee'], 2) }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($r['other_employer'], 2) }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($r['employee'], 2) }}</td>
                    <td class="px-4 py-3 text-end tabular-nums">{{ number_format($r['employer'], 2) }}</td>
                    <td class="px-4 py-3 text-end font-semibold tabular-nums">{{ number_format($r['total'], 2) }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="border-t border-slate-200 font-semibold">
                <td class="px-4 py-3">{{ __('Total') }}</td>
                <td></td>
                <td class="px-4 py-3 text-end tabular-nums">{{ number_format($totals['saudi_employee'], 2) }}</td>
                <td class="px-4 py-3 text-end tabular-nums">{{ number_format($totals['saudi_employer'], 2) }}</td>
                <td></td>
                <td class="px-4 py-3 text-end tabular-nums">{{ number_format($totals['other_employee'], 2) }}</td>
                <td class="px-4 py-3 text-end tabular-nums">{{ number_format($totals['other_employer'], 2) }}</td>
                <td class="px-4 py-3 text-end tabular-nums">{{ number_format($totals['employee'], 2) }}</td>
                <td class="px-4 py-3 text-end tabular-nums">{{ number_format($totals['employer'], 2) }}</td>
                <td class="px-4 py-3 text-end tabular-nums">{{ number_format($totals['total'], 2) }}</td>
            </tr></tfoot>
        </table>
    @endif
</div>
@endsection
