@extends('layouts.app')

@section('title', __('Project Profitability'))

@section('content')
<div class="flex items-start justify-between mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Project Profitability') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Revenue and costs for every project with activity in this period. Gross Profit subtracts COGS and supplier bills from Revenue; Net Profit also subtracts project-tagged operating expenses.') }}</p>
    </div>
    <div class="flex items-center gap-2 shrink-0">
        <a href="{{ route('app.reports.project-profitability', array_merge(request()->query(), ['export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download CSV') }}</a>
        <a href="{{ route('app.reports.project-profitability', array_merge(request()->query(), ['export' => 'excel'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download Excel') }}</a>
        <a href="{{ route('app.reports.project-profitability', array_merge(request()->query(), ['export' => 'pdf'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download PDF') }}</a>
    </div>
</div>

@include('user.reports.partials.period-selector')

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-5 py-3 font-medium">{{ __('Project') }}</th>
                <th class="px-5 py-3 font-medium text-end">{{ __('Revenue') }}</th>
                <th class="px-5 py-3 font-medium text-end">{{ __('COGS') }}</th>
                <th class="px-5 py-3 font-medium text-end">{{ __('Direct Costs (Bills)') }}</th>
                <th class="px-5 py-3 font-medium text-end">{{ __('Gross Profit') }}</th>
                <th class="px-5 py-3 font-medium text-end">{{ __('Gross Margin %') }}</th>
                <th class="px-5 py-3 font-medium text-end">{{ __('Operating Expenses') }}</th>
                <th class="px-5 py-3 font-medium text-end">{{ __('Net Profit') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-5 py-3 font-medium text-slate-800">
                        <a href="{{ route('app.projects.show', $row['project']) }}" class="hover:underline">{{ $row['project']->code }} — {{ $row['project']->name }}</a>
                    </td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($row['revenue']) }}</td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($row['cogs']) }}</td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($row['directCosts']) }}</td>
                    <td class="px-5 py-3 text-end font-semibold {{ $row['grossProfit'] >= 0 ? 'text-emerald-700' : 'text-red-600' }}">{{ \App\Support\Money::format($row['grossProfit']) }}</td>
                    <td class="px-5 py-3 text-end text-slate-500">{{ $row['grossMarginPercent'] !== null ? number_format($row['grossMarginPercent'], 1).'%' : '—' }}</td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($row['operatingExpenses']) }}</td>
                    <td class="px-5 py-3 text-end font-semibold {{ $row['netProfit'] >= 0 ? 'text-emerald-700' : 'text-red-600' }}">{{ \App\Support\Money::format($row['netProfit']) }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-5 py-10 text-center text-slate-400">{{ __('No project had revenue, costs, or expenses in this period.') }}</td></tr>
            @endforelse
        </tbody>
        @if ($rows->isNotEmpty())
            <tfoot>
                <tr class="border-t-2 border-slate-800 font-semibold text-slate-900">
                    <td class="px-5 py-3">{{ __('Total') }}</td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($totalRevenue) }}</td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($totalCogs) }}</td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($totalDirectCosts) }}</td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($totalGrossProfit) }}</td>
                    <td class="px-5 py-3 text-end"></td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($totalOperatingExpenses) }}</td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($totalNetProfit) }}</td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>
@endsection
