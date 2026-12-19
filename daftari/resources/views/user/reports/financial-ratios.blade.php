@extends('layouts.app')

@section('title', __('Financial Ratios & KPIs'))

@section('content')
@php
    $f = $data['figures'];
    $fmt = fn ($v, $suffix = '') => $v === null ? '—' : number_format($v, $suffix === '%' ? 1 : 2).$suffix;
    $groups = [
        'liquidity' => [__('Liquidity'), __('Can the company pay what it owes in the next 12 months?'), [
            'current_ratio' => [__('Current ratio'), '', __('Current assets ÷ current liabilities. Above 1 is comfortable.')],
            'quick_ratio' => [__('Quick ratio'), '', __('(Cash + receivables) ÷ current liabilities — ignores stock.')],
            'cash_ratio' => [__('Cash ratio'), '', __('Cash and bank ÷ current liabilities.')],
        ]],
        'profitability' => [__('Profitability'), __('How much of each riyal of sales is kept as profit?'), [
            'gross_margin' => [__('Gross margin'), '%', __('Gross profit ÷ net sales.')],
            'operating_margin' => [__('Operating margin'), '%', __('Operating profit ÷ net sales.')],
            'net_margin' => [__('Net margin'), '%', __('Net profit ÷ net sales.')],
            'return_on_equity' => [__('Return on equity'), '%', __('Net profit for the period ÷ equity at period end.')],
        ]],
        'efficiency' => [__('Efficiency'), __('How fast cash moves through receivables, stock and payables.'), [
            'dso' => [__('Days sales outstanding'), ' '.__('days'), __('Receivables ÷ net sales × days in period. Lower is better.')],
            'dpo' => [__('Days payables outstanding'), ' '.__('days'), __('Payables ÷ cost of goods sold × days in period.')],
            'inventory_days' => [__('Days of inventory'), ' '.__('days'), __('Inventory ÷ cost of goods sold × days in period.')],
        ]],
        'leverage' => [__('Leverage'), __('How much of the business is funded by debt.'), [
            'debt_to_equity' => [__('Debt to equity'), '', __('Total liabilities ÷ total equity.')],
            'liabilities_to_assets' => [__('Liabilities to assets'), '%', __('Total liabilities ÷ total assets.')],
        ]],
    ];
@endphp

<div class="mb-6">
    <h2 class="text-lg font-semibold text-slate-900">{{ __('Financial Ratios & KPIs') }}</h2>
    <p class="text-sm text-slate-500 mt-1">{{ __('Key health indicators worked out from your balance sheet (as at the end of the period) and income statement (for the period).') }}</p>
</div>

@include('user.reports.partials.period-selector')

<div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    @foreach ([
        [__('Net sales'), $f['revenue']], [__('Gross profit'), $f['grossProfit']],
        [__('Net profit'), $f['netProfit']], [__('Working capital'), $f['workingCapital']],
    ] as [$label, $value])
        <div class="bg-white rounded-xl border border-slate-100 p-5">
            <p class="text-xs text-slate-400">{{ $label }}</p>
            <p class="text-xl font-bold {{ $value < 0 ? 'text-red-600' : 'text-slate-900' }} mt-1">{{ \App\Support\Money::format($value) }}</p>
        </div>
    @endforeach
</div>

<div class="grid lg:grid-cols-2 gap-6">
    @foreach ($groups as $key => [$title, $blurb, $rows])
        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h3 class="font-semibold text-slate-900">{{ $title }}</h3>
            <p class="text-xs text-slate-500 mb-3">{{ $blurb }}</p>
            <dl class="divide-y divide-slate-100">
                @foreach ($rows as $k => [$label, $suffix, $help])
                    <div class="py-3 flex items-start justify-between gap-4">
                        <div><dt class="text-sm font-medium text-slate-700">{{ $label }}</dt><dd class="text-xs text-slate-400">{{ $help }}</dd></div>
                        <span class="text-lg font-bold text-slate-900 whitespace-nowrap">{{ $fmt($data['groups'][$key][$k], $suffix) }}</span>
                    </div>
                @endforeach
            </dl>
        </div>
    @endforeach
</div>

<p class="mt-4 text-xs text-slate-400">{{ __('A dash means the ratio can\'t be worked out (for example no sales in the period). Receivables, payables and inventory are picked by account code (1200/1250, 2000, 1400, including customer and supplier sub-accounts); every other asset or liability counts as current except fixed assets (15xx) and non-current liabilities (2280). Efficiency ratios use the period length of :d days.', ['d' => $data['days']]) }}</p>
@endsection
