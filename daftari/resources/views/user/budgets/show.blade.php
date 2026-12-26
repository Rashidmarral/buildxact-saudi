@extends('layouts.app')

@section('title', $budget->name)

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-xl font-bold text-slate-900">{{ $budget->name }}</h1>
        <p class="text-sm text-slate-500 mt-1">
            {{ __('Fiscal year') }} {{ $budget->fiscal_year }}
            @if ($budget->costCenter)
                &middot; {{ __('Cost center') }}: {{ $budget->costCenter->code }} — {{ $budget->costCenter->name }}
            @endif
            @if ($isCustomRange)
                &middot; {{ __('Showing :from to :to', ['from' => $fromDate, 'to' => $toDate]) }}
            @endif
        </p>
    </div>
    <div class="flex items-center gap-2">
        <a href="{{ route('app.budgets.show', array_merge(request()->query(), ['budget' => $budget, 'export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download CSV') }}</a>
        <a href="{{ route('app.budgets.show', array_merge(request()->query(), ['budget' => $budget, 'export' => 'pdf'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download PDF') }}</a>
        @if ($budget->status === 'draft')
            <form method="POST" action="{{ route('app.budgets.activate', $budget) }}">
                @csrf
                <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Activate') }}</button>
            </form>
        @else
            <span class="rounded-full bg-green-100 px-3 py-1 text-xs font-medium text-green-700">{{ __('Active') }}</span>
        @endif
        <a href="{{ route('app.budgets.phasing', $budget) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Phase by month') }}</a>
        @if (empty($monthly))
            <a href="{{ route('app.budgets.show', ['budget' => $budget, 'view' => 'monthly']) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Monthly view') }}</a>
        @else
            <a href="{{ route('app.budgets.show', $budget) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Summary view') }}</a>
        @endif
        <details class="relative">
            <summary class="cursor-pointer list-none rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Copy to another year') }}</summary>
            <form method="POST" action="{{ route('app.budgets.copy', $budget) }}" class="absolute end-0 z-20 mt-2 w-72 space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-lg">
                @csrf
                <div>
                    <label class="block text-xs font-medium text-slate-600">{{ __('Fiscal year') }}</label>
                    <input type="number" name="fiscal_year" value="{{ $budget->fiscal_year + 1 }}" min="2000" max="2100" required class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-600">{{ __('Raise or lower amounts by (%)') }}</label>
                    <input type="number" name="percent_change" value="0" step="0.1" min="-90" max="500" class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm">
                </div>
                <label class="flex items-center gap-2 text-xs text-slate-600">
                    <input type="hidden" name="keep_phasing" value="0">
                    <input type="checkbox" name="keep_phasing" value="1" checked class="rounded border-slate-300">
                    {{ __('Keep the month-by-month split') }}
                </label>
                <button type="submit" class="w-full rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Create draft copy') }}</button>
            </form>
        </details>
        <a href="{{ route('app.budgets.edit', $budget) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Edit') }}</a>
        <form method="POST" action="{{ route('app.budgets.destroy', $budget) }}" data-confirm="{{ __('Delete this budget?') }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-600 hover:bg-red-50">{{ __('Delete') }}</button>
        </form>
    </div>
</div>

@if (! empty($monthly))
<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto mb-6">
    <table class="min-w-full text-xs">
        <thead><tr class="text-slate-500 border-b border-slate-100">
            <th class="px-3 py-3 text-start font-medium">{{ __('Account') }}</th>
            @foreach (range(1, 12) as $m)<th class="px-2 py-3 text-end font-medium">{{ \Illuminate\Support\Carbon::create(2000, $m, 1)->translatedFormat('M') }}</th>@endforeach
            <th class="px-3 py-3 text-end font-medium">{{ __('Year') }}</th>
        </tr></thead>
        <tbody>
        @foreach ($monthly as $row)
            @php($rev = $row['account']->type === 'revenue')
            <tr class="border-t border-slate-100">
                <td class="px-3 pt-2 whitespace-nowrap font-medium" rowspan="3">{{ $row['account']->code }} — {{ $row['account']->name }}</td>
                @foreach (range(1, 12) as $m)<td class="px-2 pt-2 text-end tabular-nums text-slate-400">{{ number_format($row['budget'][$m], 0) }}</td>@endforeach
                <td class="px-3 pt-2 text-end tabular-nums text-slate-400">{{ number_format(array_sum($row['budget']), 0) }}</td>
            </tr>
            <tr>
                @foreach (range(1, 12) as $m)<td class="px-2 text-end tabular-nums">{{ number_format($row['actual'][$m], 0) }}</td>@endforeach
                <td class="px-3 text-end tabular-nums font-semibold">{{ number_format(array_sum($row['actual']), 0) }}</td>
            </tr>
            <tr>
                @foreach (range(1, 12) as $m)
                    @php($v = $row['actual'][$m] - $row['budget'][$m])
                    <td class="px-2 pb-2 text-end tabular-nums {{ ($rev ? $v < 0 : $v > 0) && abs($v) >= 0.5 ? 'text-red-600' : 'text-emerald-600' }}">{{ number_format($v, 0) }}</td>
                @endforeach
                @php($vy = array_sum($row['actual']) - array_sum($row['budget']))
                <td class="px-3 pb-2 text-end tabular-nums font-semibold {{ ($rev ? $vy < 0 : $vy > 0) && abs($vy) >= 0.5 ? 'text-red-600' : 'text-emerald-600' }}">{{ number_format($vy, 0) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <p class="px-4 py-3 text-xs text-slate-400">{{ __('For each account: budget (grey), actual, then variance. Red is unfavourable.') }}</p>
</div>
@endif

<div class="bg-white rounded-xl border border-slate-100 p-4 mb-6">
    <form method="GET" class="flex flex-wrap items-center gap-3">
        <label class="text-xs text-slate-400">{{ __('Compare actuals for') }}</label>
        <input type="date" name="from" value="{{ $fromDate }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        <span class="text-slate-400 text-sm">{{ __('to') }}</span>
        <input type="date" name="to" value="{{ $toDate }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        <button type="submit" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Apply') }}</button>
        @if ($isCustomRange)
            <a href="{{ route('app.budgets.show', $budget) }}" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('Reset to fiscal year') }}</a>
        @endif
    </form>
</div>

<div class="grid sm:grid-cols-3 gap-4 mb-6">
    <div class="bg-white rounded-xl border border-slate-100 p-5">
        <p class="text-xs font-medium text-slate-500">{{ __('Total budgeted') }}</p>
        <p class="text-xl font-bold text-slate-900 mt-1">{{ \App\Support\Money::format($totalBudgeted) }}</p>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-5">
        <p class="text-xs font-medium text-slate-500">{{ __('Total actual') }}</p>
        <p class="text-xl font-bold text-slate-900 mt-1">{{ \App\Support\Money::format($totalActual) }}</p>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-5">
        <p class="text-xs font-medium text-slate-500">{{ __('Variance') }}</p>
        @php($totalVariance = $totalActual - $totalBudgeted)
        <p class="text-xl font-bold mt-1 {{ $totalVariance > 0 ? 'text-red-600' : 'text-emerald-600' }}">{{ \App\Support\Money::format($totalVariance) }}</p>
    </div>
</div>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No account budgets set yet.') }} <a href="{{ route('app.budgets.edit', $budget) }}" class="text-brand-700 font-semibold hover:underline">{{ __('Add some') }}</a>.</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium">{{ __('Account') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Budgeted') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Actual') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Variance') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('% used') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-6 py-3">
                            <span class="text-slate-400">{{ $row['account']->code }}</span> {{ $row['account']->name }}
                        </td>
                        <td class="px-6 py-3 text-end">{{ \App\Support\Money::format($row['budgeted']) }}</td>
                        <td class="px-6 py-3 text-end">{{ \App\Support\Money::format($row['actual']) }}</td>
                        <td class="px-6 py-3 text-end font-medium {{ $row['unfavorable'] ? 'text-red-600' : 'text-emerald-600' }}">{{ \App\Support\Money::format($row['variance']) }}</td>
                        <td class="px-6 py-3 text-end text-slate-500">
                            {{ $row['budgeted'] > 0 ? number_format(($row['actual'] / $row['budgeted']) * 100, 0) : '—' }}{{ $row['budgeted'] > 0 ? '%' : '' }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>

<a href="{{ route('app.budgets.index') }}" class="mt-6 inline-block text-sm font-semibold text-brand-700 hover:underline">{{ __('Back to budgets') }}</a>
@endsection
