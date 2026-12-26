@extends('layouts.app')

@section('title', __('Income statement comparison'))

@php
    $pct = fn (float $cur, ?float $prior) => ($prior === null || abs($prior) < 0.005) ? null : ($cur - $prior) / abs($prior) * 100;
    // Income going up and expenses going down are good news.
    $tone = fn (float $change, bool $isIncome) => abs($change) < 0.005 ? 'text-slate-400' : (($change > 0) === $isIncome ? 'text-emerald-600' : 'text-red-600');
@endphp

@section('content')
<div class="flex items-start justify-between mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Income statement comparison') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('The selected period side by side with another one, with the change for every line. Totals match the income statement.') }}</p>
    </div>
    <div class="flex items-center gap-2">
        <a href="{{ route('app.reports.income-statement-comparison', array_merge(request()->query(), ['export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50">{{ __('Export CSV') }}</a>
    </div>
</div>

@include('user.reports.partials.period-selector', ['showCompare' => true, 'compare' => $compare])

<div class="mb-3 text-xs text-slate-500">
    {{ __('Current') }}: {{ $period['from']->format('d/m/Y') }} ~ {{ $period['to']->format('d/m/Y') }}
    @if ($hasPrior)
        &nbsp;·&nbsp; {{ __('Comparison') }}: {{ $priorPeriod['from']->format('d/m/Y') }} ~ {{ $priorPeriod['to']->format('d/m/Y') }}
    @endif
</div>

<div class="overflow-x-auto rounded-xl border border-slate-100 bg-white shadow-sm">
    <table class="w-full text-sm">
        <thead>
            <tr class="border-b-2 border-slate-200 bg-slate-50 text-slate-500">
                <th class="px-5 py-3 text-start font-semibold">{{ __('Account') }}</th>
                <th class="px-5 py-3 text-end font-semibold">{{ __('Current') }}</th>
                @if ($hasPrior)
                    <th class="px-5 py-3 text-end font-semibold">{{ __('Comparison') }}</th>
                    <th class="px-5 py-3 text-end font-semibold">{{ __('Change') }}</th>
                    <th class="px-5 py-3 text-end font-semibold">{{ __('Change %') }}</th>
                @endif
            </tr>
        </thead>
        <tbody>
        @php
            $cols = $hasPrior ? 5 : 2;
            $totalRow = function (string $label, string $key, bool $isIncome, string $class) use ($totals, $hasPrior, $pct, $tone) {
                $t = $totals[$key]; $change = $t['cur'] - ($t['prior'] ?? 0); $p = $pct($t['cur'], $t['prior']);
                $html = '<tr class="'.$class.'"><td class="px-5 py-2.5">'.e($label).'</td><td class="px-5 py-2.5 text-end tabular-nums">'.number_format($t['cur'], 2).'</td>';
                if ($hasPrior) {
                    $html .= '<td class="px-5 py-2.5 text-end tabular-nums">'.number_format($t['prior'], 2).'</td>'
                        .'<td class="px-5 py-2.5 text-end tabular-nums '.$tone($change, $isIncome).'">'.number_format($change, 2).'</td>'
                        .'<td class="px-5 py-2.5 text-end tabular-nums '.$tone($change, $isIncome).'">'.($p === null ? '—' : number_format($p, 1).'%').'</td>';
                }

                return new \Illuminate\Support\HtmlString($html.'</tr>');
            };
        @endphp

        @foreach (['directIncome', 'directExpenses'] as $key)
            @include('user.reports.partials.income-statement-comparison-section', ['section' => $sections[$key], 'cols' => $cols])
        @endforeach
        {{ $totalRow(__('Gross profit'), 'grossProfit', true, 'bg-amber-50 font-bold text-amber-900') }}

        @foreach (['otherIncome', 'indirectExpenses'] as $key)
            @include('user.reports.partials.income-statement-comparison-section', ['section' => $sections[$key], 'cols' => $cols])
        @endforeach
        {{ $totalRow(__('Net profit'), 'netProfit', true, 'bg-emerald-50 font-bold text-emerald-900') }}
        </tbody>
    </table>
</div>
@endsection
