@extends('layouts.app')

@section('title', __('Dashboard'))

@section('content')
<div class="mb-6 overflow-hidden rounded-2xl bg-gradient-to-br from-brand-900 via-brand-800 to-brand-700 px-6 py-6 shadow-card sm:px-8 sm:py-7">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-accent-300">{{ Auth::user()->company->name }}</p>
            <h1 class="mt-1 text-xl font-bold text-white sm:text-2xl">{{ __('Welcome back, :name', ['name' => explode(' ', Auth::user()->name)[0]]) }}</h1>
            <p class="mt-1 text-sm text-brand-200">{{ \App\Support\PlatformFormat::date(now()) }}</p>
        </div>
        <div x-data="{ open: false }" class="relative">
            <button type="button" @click="open = !open" class="rounded-lg bg-white/10 px-3 py-2 text-xs font-semibold text-white hover:bg-white/20">{{ __('Customize dashboard') }}</button>
            <form method="POST" action="{{ route('app.dashboard.preferences') }}" x-show="open" x-cloak @click.outside="open = false" class="absolute end-0 z-30 mt-2 w-64 rounded-xl border border-slate-200 bg-white p-4 text-start shadow-xl">
                @csrf
                <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400">{{ __('Show on my dashboard') }}</p>
                @foreach (\App\Http\Controllers\User\DashboardController::SECTIONS as $key => $label)
                    @if ($key === 'modules' && ! $charts['anyModuleEnabled'])
                        {{-- No modules installed yet: keep the stored choice as it is instead of silently hiding them for later. --}}
                        @unless (in_array('modules', $hiddenSections)) <input type="hidden" name="visible[]" value="modules"> @endunless
                        @continue
                    @endif
                    <label class="flex items-center gap-2 py-1 text-sm text-slate-700">
                        <input type="checkbox" name="visible[]" value="{{ $key }}" @checked(! in_array($key, $hiddenSections)) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        {{ __($label) }}
                    </label>
                @endforeach
                <button class="mt-3 w-full rounded-lg bg-brand-600 px-3 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save') }}</button>
            </form>
        </div>
        <div class="hidden h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-white/10 text-accent-300 shadow-glow sm:flex">
            @include('partials.icon', ['name' => 'dashboard', 'class' => 'h-6 w-6'])
        </div>
    </div>
</div>

@if ($vatDue)
    <div class="mb-6 rounded-2xl border {{ $vatDue['overdue'] ? 'border-red-200 bg-red-50' : 'border-amber-200 bg-amber-50' }} p-4 flex items-center justify-between">
        <div class="flex items-center gap-3">
            @include('partials.icon', ['name' => 'alert', 'class' => 'h-5 w-5 shrink-0 '.($vatDue['overdue'] ? 'text-red-600' : 'text-amber-600')])
            <div>
                <p class="text-sm font-semibold {{ $vatDue['overdue'] ? 'text-red-800' : 'text-amber-800' }}">
                    {{ $vatDue['label_en'] }} {{ __('VAT return') }}
                    @if ($vatDue['overdue'])
                        {{ __('is overdue — it was due :date.', ['date' => $vatDue['due_date']->format('d M Y')]) }}
                    @else
                        {{ __('is due by :date.', ['date' => $vatDue['due_date']->format('d M Y')]) }}
                    @endif
                </p>
                <p class="text-xs {{ $vatDue['overdue'] ? 'text-red-600' : 'text-amber-600' }} mt-0.5">{{ $vatDue['label_ar'] }}</p>
            </div>
        </div>
        <a href="{{ route('app.reports.vat-returns.create', ['year' => $vatDue['start']->year, 'index' => $vatDue['index']]) }}" class="shrink-0 rounded-lg {{ $vatDue['overdue'] ? 'bg-red-600 hover:bg-red-700' : 'bg-amber-600 hover:bg-amber-700' }} px-4 py-2 text-sm font-semibold text-white">{{ __('Record it') }}</a>
    </div>
@endif

@if ($zatcaSlaWarning)
    <div class="mb-6 rounded-2xl border {{ $zatcaSlaWarning['breached'] ? 'border-red-200 bg-red-50' : 'border-amber-200 bg-amber-50' }} p-4 flex items-center justify-between">
        <div class="flex items-center gap-3">
            @include('partials.icon', ['name' => 'alert', 'class' => 'h-5 w-5 shrink-0 '.($zatcaSlaWarning['breached'] ? 'text-red-600' : 'text-amber-600')])
            <div>
                <p class="text-sm font-semibold {{ $zatcaSlaWarning['breached'] ? 'text-red-800' : 'text-amber-800' }}">
                    @if ($zatcaSlaWarning['breached'])
                        {{ trans_choice(':count simplified (B2C) invoice|:count simplified (B2C) invoices', $zatcaSlaWarning['count'], ['count' => $zatcaSlaWarning['count']]) }}
                        {{ __('missed ZATCA\'s 24-hour reporting window — the oldest is :hours hours old.', ['hours' => $zatcaSlaWarning['oldest_hours']]) }}
                    @else
                        {{ trans_choice(':count simplified (B2C) invoice|:count simplified (B2C) invoices', $zatcaSlaWarning['count'], ['count' => $zatcaSlaWarning['count']]) }}
                        {{ __('still unreported and approaching ZATCA\'s 24-hour deadline — the oldest is :hours hours old.', ['hours' => $zatcaSlaWarning['oldest_hours']]) }}
                    @endif
                </p>
                <p class="text-xs {{ $zatcaSlaWarning['breached'] ? 'text-red-600' : 'text-amber-600' }} mt-0.5">{{ __('Sync them to ZATCA now, or switch to a faster sync frequency in ZATCA settings.') }}</p>
            </div>
        </div>
        <a href="{{ route('app.zatca.dashboard') }}" class="shrink-0 rounded-lg {{ $zatcaSlaWarning['breached'] ? 'bg-red-600 hover:bg-red-700' : 'bg-amber-600 hover:bg-amber-700' }} px-4 py-2 text-sm font-semibold text-white">{{ __('Sync now') }}</a>
    </div>
@endif

@php($pendingSteps = collect($checklist)->reject(fn ($step) => $step['done']))
@if ($pendingSteps->isNotEmpty())
    <div class="mb-6 rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
        <h2 class="mb-1 font-semibold text-slate-900">{{ __('Get started in a few steps') }}</h2>
        <p class="mb-4 text-sm text-slate-500">{{ __('A quick checklist to get your books set up.') }}</p>
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach ($checklist as $step)
                <a href="{{ route($step['route']) }}" class="flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm transition-colors {{ $step['done'] ? 'text-slate-400' : 'text-slate-700 hover:bg-slate-50' }}">
                    <span class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-xs {{ $step['done'] ? 'bg-brand-500 text-white' : 'border-2 border-slate-200' }}">
                        @if ($step['done'])
                            @include('partials.icon', ['name' => 'check-circle', 'class' => 'h-3.5 w-3.5'])
                        @endif
                    </span>
                    <span class="{{ $step['done'] ? 'line-through' : '' }}">{{ $step['label'] }}</span>
                </a>
            @endforeach
        </div>
    </div>
@endif

<div class="@if (in_array('stats', $hiddenSections)) hidden @endif grid grid-cols-2 gap-4 sm:gap-5 lg:grid-cols-4">
    {{--
        Professional-portal design pass: this used to pull a different
        hue from the rainbow for almost every card (teal, cyan, violet,
        purple, rose, sky...) with no underlying logic. Retinted to a
        small, intentional system instead — brand/navy for the primary
        structural metrics, accent/gold for "money pending or held
        elsewhere, worth a look", emerald for genuine success (cash
        actually in), red for genuine danger (overdue), slate for
        routine/neutral outflows that aren't inherently bad news.
    --}}
    <form method="GET" class="col-span-full flex items-center justify-end gap-2 text-xs text-slate-500">
        <label for="dashboard-period" class="font-medium">{{ __('Show figures for') }}</label>
        <select id="dashboard-period" name="period" onchange="this.form.submit()" class="rounded-lg border border-slate-200 bg-white py-1.5 text-xs focus:border-brand-500 focus:ring-brand-500">
            @foreach ($periodNames as $key => $name)
                <option value="{{ $key }}" @selected($preset === $key)>{{ $name }}</option>
            @endforeach
        </select>
    </form>
    @foreach ([
        ['label' => __('Total invoiced'), 'value' => \App\Support\Money::format($stats['total_invoiced']), 'icon' => 'sales', 'accent' => 'from-brand-700 to-brand-500'],
        ['label' => __('Outstanding'), 'value' => \App\Support\Money::format($stats['total_outstanding']), 'icon' => 'clock', 'accent' => 'from-accent-600 to-accent-400'],
        ['label' => $periodLabels['paid'], 'value' => \App\Support\Money::format($stats['total_paid_this_month']), 'icon' => 'check-circle', 'accent' => 'from-emerald-600 to-emerald-400'],
        ['label' => $periodLabels['expenses'], 'value' => \App\Support\Money::format($stats['total_expenses_this_month']), 'icon' => 'purchases', 'accent' => 'from-slate-600 to-slate-400'],
        ['label' => $periodLabels['purchases'], 'value' => \App\Support\Money::format($stats['total_purchases_this_month']), 'icon' => 'bank', 'accent' => 'from-slate-700 to-slate-500'],
        ['label' => __('Open quotations'), 'value' => $stats['open_quotations'], 'icon' => 'clipboard', 'accent' => 'from-brand-400 to-brand-300'],
        ['label' => __('Overdue invoices'), 'value' => $stats['overdue_count'], 'icon' => 'alert', 'accent' => 'from-red-600 to-rose-500'],
        [
            'label' => $periodLabels['profit'], 'value' => \App\Support\Money::format($stats['profit_this_month']), 'icon' => 'trend-up',
            'accent' => $stats['profit_this_month'] >= 0 ? 'from-emerald-600 to-emerald-400' : 'from-slate-600 to-slate-400',
            ...($stats['profit_this_month_has_adjustments'] && Auth::user()->company->hasFeature('financial_statements') ? [
                'route' => 'app.reports.income-statement', 'routeParams' => ['period' => $preset],
                'note' => __('Includes a prior-period adjustment — tap for details'),
            ] : []),
        ],
        ...($stats['custody_outstanding'] !== null ? [[
            'label' => __('Cash out with custodians'), 'value' => \App\Support\Money::format($stats['custody_outstanding']),
            'icon' => 'team', 'accent' => 'from-accent-500 to-accent-300', 'route' => 'app.cash-custody.index',
        ]] : []),
    ] as $card)
        <{{ isset($card['route']) ? 'a' : 'div' }} @if (isset($card['route'])) href="{{ route($card['route'], $card['routeParams'] ?? []) }}" @endif class="card-hover rounded-2xl border border-slate-100 bg-white p-5 shadow-card block">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-slate-500">{{ $card['label'] }}</span>
                <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-gradient-to-br {{ $card['accent'] }} text-white">
                    @include('partials.icon', ['name' => $card['icon'], 'class' => 'h-4 w-4'])
                </span>
            </div>
            <div class="mt-3 text-xl font-bold text-slate-900 sm:text-2xl">{{ $card['value'] }}</div>
            @if (isset($card['note']))
                <p class="mt-1 text-xs font-medium text-amber-600">{{ $card['note'] }}</p>
            @endif
        </{{ isset($card['route']) ? 'a' : 'div' }}>
    @endforeach
    @if (($stats['foreign_documents'] ?? 0) > 0)
        <p class="col-span-full text-xs text-slate-400">{{ __('Includes :count foreign-currency documents converted to :currency at their booking rate.', ['count' => $stats['foreign_documents'], 'currency' => Auth::user()->company->currency]) }}</p>
    @endif
</div>

@if ($cashPosition)
    <div class="@if (in_array('cash_position', $hiddenSections)) hidden @endif mt-6 rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="font-semibold text-slate-900">{{ __('Cash & bank balances') }}</h2>
                <p class="text-xs text-slate-400">{{ __('What is in your bank and cash accounts right now, from the ledger.') }}</p>
            </div>
            <div class="text-end">
                <p class="text-xs text-slate-500">{{ __('Total') }}@if ($cashPosition['has_foreign']) ({{ $company->currency }}) @endif</p>
                <p class="text-2xl font-bold {{ $cashPosition['total'] < 0 ? 'text-red-600' : 'text-slate-900' }}">{{ \App\Support\Money::format($cashPosition['total']) }}</p>
            </div>
        </div>
        <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($cashPosition['accounts']->take(8) as $row)
                <a href="{{ route('app.reports.bank-account-statement', ['bank_account_id' => $row['account']->id]) }}" class="card-hover flex items-center justify-between gap-3 rounded-xl border border-slate-100 px-4 py-3">
                    <span class="flex min-w-0 items-center gap-2">
                        <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-600">@include('partials.icon', ['name' => $row['account']->type === 'cash' ? 'income' : 'bank', 'class' => 'h-4 w-4'])</span>
                        <span class="truncate text-sm font-medium text-slate-700">{{ $row['account']->name }}</span>
                    </span>
                    <span class="shrink-0 text-sm font-semibold tabular-nums {{ $row['balance'] < 0 ? 'text-red-600' : 'text-slate-900' }}">{{ \App\Support\Money::format($row['balance'], $row['currency']) }}</span>
                </a>
            @endforeach
        </div>
        @if ($cashPosition['accounts']->count() > 8)
            <a href="{{ route('app.bank-accounts.index') }}" class="mt-3 inline-block text-xs font-semibold text-brand-700 hover:underline">{{ __('View all :count accounts', ['count' => $cashPosition['accounts']->count()]) }}</a>
        @endif
    </div>
@endif

<div class="mt-6 grid gap-5 lg:grid-cols-3">
    <div class="@if (in_array('sales_purchases', $hiddenSections)) hidden @endif rounded-2xl border border-slate-100 bg-white p-6 shadow-card lg:col-span-2">
        <h2 class="mb-1 font-semibold text-slate-900">{{ __('Sales & Purchases') }}</h2>
        <p class="mb-4 text-sm text-slate-500">{{ __('Last 7 days.') }}</p>
        <div class="h-72">
            <canvas id="chart-sales-purchases"></canvas>
        </div>
    </div>

    <div class="@if (in_array('top_items', $hiddenSections)) hidden @endif rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
        <h2 class="mb-1 font-semibold text-slate-900">{{ __('Top Selling Products') }}</h2>
        <p class="mb-4 text-sm text-slate-500">{{ __('Last 30 days.') }}</p>
        @if ($charts['topItems']->isEmpty())
            <p class="flex h-56 items-center justify-center text-sm text-slate-400">{{ __('No sales yet.') }}</p>
        @else
            <div class="h-56">
                <canvas id="chart-top-items"></canvas>
            </div>
        @endif
    </div>
</div>

<div class="mt-5 grid gap-5 lg:grid-cols-3">
    <div class="@if (in_array('payment_flow', $hiddenSections)) hidden @endif rounded-2xl border border-slate-100 bg-white p-6 shadow-card lg:col-span-2">
        <h2 class="mb-1 font-semibold text-slate-900">{{ __('Payment Sent & Received') }}</h2>
        <p class="mb-4 text-sm text-slate-500">{{ __('Last 7 days.') }}</p>
        @if (array_sum($charts['paymentFlow']['received']) + array_sum($charts['paymentFlow']['sent']) <= 0)
            <p class="flex h-72 items-center justify-center text-sm text-slate-400">{{ __('No payments recorded this week.') }}</p>
        @else
            <div class="h-72">
                <canvas id="chart-payment-flow"></canvas>
            </div>
        @endif
    </div>

    <div class="@if (in_array('top_customers', $hiddenSections)) hidden @endif rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
        <h2 class="mb-1 font-semibold text-slate-900">{{ __('Top Customers') }}</h2>
        <p class="mb-4 text-sm text-slate-500">{{ __('Last 90 days.') }}</p>
        @if ($charts['topCustomers']->isEmpty())
            <p class="flex h-56 items-center justify-center text-sm text-slate-400">{{ __('No sales yet.') }}</p>
        @else
            <div class="h-56">
                <canvas id="chart-top-customers"></canvas>
            </div>
        @endif
    </div>
</div>

<div class="mt-5 grid gap-5 lg:grid-cols-2">
    <div class="@if (in_array('payment_methods', $hiddenSections)) hidden @endif rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
        <h2 class="mb-1 font-semibold text-slate-900">{{ __('Sales by Payment Method') }}</h2>
        <p class="mb-4 text-sm text-slate-500">{{ __('Last 90 days.') }}</p>
        @php($paymentLabels = ['cash' => __('Cash'), 'bank_transfer' => __('Bank transfer'), 'card' => __('Card'), 'other' => __('Other')])
        @php($paymentMax = $charts['paymentMethods']->max() ?: 1)
        @if ($charts['paymentMethods']->isEmpty())
            <p class="flex h-40 items-center justify-center text-sm text-slate-400">{{ __('No payments recorded yet.') }}</p>
        @else
            <div class="space-y-3">
                @foreach ($charts['paymentMethods'] as $method => $amount)
                    <div>
                        <div class="mb-1 flex items-center justify-between text-sm">
                            <span class="text-slate-600">{{ $paymentLabels[$method] ?? ucfirst(str_replace('_', ' ', $method)) }}</span>
                            <span class="font-semibold text-slate-900">{{ \App\Support\Money::format($amount) }}</span>
                        </div>
                        <div class="h-2 overflow-hidden rounded-full bg-slate-100">
                            <div class="h-full rounded-full bg-gradient-to-r from-brand-500 to-emerald-400" style="width: {{ max(4, round($amount / $paymentMax * 100)) }}%"></div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    <div class="@if (in_array('aging', $hiddenSections)) hidden @endif rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
        <h2 class="mb-1 font-semibold text-slate-900">{{ __('Receivables Aging') }}</h2>
        <p class="mb-4 text-sm text-slate-500">{{ __('Outstanding invoice balances by how overdue they are.') }}</p>
        @php($agingLabels = ['current' => __('Current'), '1_30' => __('1–30 days'), '31_60' => __('31–60 days'), '61_plus' => __('61+ days')])
        @php($agingMax = max(array_merge(array_values($aging), [1])))
        <div class="space-y-3">
            @foreach ($agingLabels as $key => $label)
                <div>
                    <div class="mb-1 flex items-center justify-between text-sm">
                        <span class="text-slate-600">{{ $label }}</span>
                        <span class="font-semibold {{ $key !== 'current' && $aging[$key] > 0 ? 'text-amber-700' : 'text-slate-900' }}">{{ \App\Support\Money::format($aging[$key]) }}</span>
                    </div>
                    <div class="h-2 overflow-hidden rounded-full bg-slate-100">
                        <div class="h-full rounded-full {{ $key === 'current' ? 'bg-gradient-to-r from-emerald-600 to-emerald-400' : 'bg-gradient-to-r from-accent-600 to-accent-400' }}" style="width: {{ $aging[$key] > 0 ? max(4, round($aging[$key] / $agingMax * 100)) : 0 }}%"></div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>

@if ($charts['anyModuleEnabled'])
    <div class="@if (in_array('modules', $hiddenSections)) hidden @endif mt-8 flex items-center gap-2">
        <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-gradient-to-br from-brand-700 to-brand-900 text-white">
            @include('partials.icon', ['name' => 'dashboard', 'class' => 'h-4 w-4'])
        </span>
        <div>
            <h2 class="font-semibold text-slate-900">{{ __('Your Modules') }}</h2>
            <p class="text-xs text-slate-400">{{ __('Activity across the paid modules installed for your company.') }}</p>
        </div>
    </div>
@endif

@if ($charts['machineryEnabled'])
    <div class="mt-4 grid gap-5 lg:grid-cols-3">
        <div class="rounded-2xl border border-slate-100 bg-white p-6 shadow-card lg:col-span-2">
            <div class="mb-1 flex items-center gap-2">
                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-amber-500 to-orange-500 text-white">
                    @include('partials.icon', ['name' => 'machinery', 'class' => 'h-3.5 w-3.5'])
                </span>
                <h2 class="font-semibold text-slate-900">{{ __('Machinery Revenue vs. Cost') }}</h2>
            </div>
            <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('Top machines by revenue, all time.') }}</p>
            @if ($charts['machineryTopMachines']->isEmpty())
                <p class="flex h-72 items-center justify-center text-sm text-slate-400">{{ __('No machinery revenue or cost recorded yet.') }}</p>
            @else
                <div class="h-72">
                    <canvas id="chart-machinery-top"></canvas>
                </div>
            @endif
        </div>

        <div class="rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
            <div class="mb-1 flex items-center gap-2">
                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-amber-500 to-orange-500 text-white">
                    @include('partials.icon', ['name' => 'machinery', 'class' => 'h-3.5 w-3.5'])
                </span>
                <h2 class="font-semibold text-slate-900">{{ __('Fleet Status') }}</h2>
            </div>
            <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('Every machine, right now.') }}</p>
            @if ($charts['machineryFleetStatus']->isEmpty())
                <p class="flex h-56 items-center justify-center text-sm text-slate-400">{{ __('No machinery registered yet.') }}</p>
            @else
                <div class="h-56">
                    <canvas id="chart-machinery-fleet-status"></canvas>
                </div>
            @endif
        </div>
    </div>

    <div class="mt-5 rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
        <div class="mb-1 flex items-center gap-2">
            <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-amber-500 to-orange-500 text-white">
                @include('partials.icon', ['name' => 'machinery', 'class' => 'h-3.5 w-3.5'])
            </span>
            <h2 class="font-semibold text-slate-900">{{ __('Machinery Revenue Trend') }}</h2>
        </div>
        <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('Rental and sale invoices tagged to a machine, last 6 months.') }}</p>
        @if (array_sum($charts['machineryRevenueTrend']['revenue']) <= 0)
            <p class="flex h-64 items-center justify-center text-sm text-slate-400">{{ __('No machinery revenue recorded in this period.') }}</p>
        @else
            <div class="h-64">
                <canvas id="chart-machinery-revenue-trend"></canvas>
            </div>
        @endif
    </div>
@endif

@if ($charts['projectCashFlowEnabled'])
    <div class="mt-5 rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
        <div class="mb-1 flex items-center gap-2">
            <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-teal-500 to-cyan-500 text-white">
                @include('partials.icon', ['name' => 'trend-up', 'class' => 'h-3.5 w-3.5'])
            </span>
            <h2 class="font-semibold text-slate-900">{{ __('Project Cash Flow') }}</h2>
        </div>
        <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('Revenue vs. costs, top 6 projects by revenue.') }}</p>
        @if ($charts['projectCashFlowTopProjects']->isEmpty())
            <p class="flex h-64 items-center justify-center text-sm text-slate-400">{{ __('No projects yet.') }}</p>
        @else
            <div class="h-64">
                <canvas id="chart-project-cash-flow"></canvas>
            </div>
        @endif
    </div>
@endif

<div class="mt-5 grid gap-5 lg:grid-cols-3">
    @if ($charts['restaurantEnabled'])
        <div class="rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
            <div class="mb-1 flex items-center gap-2">
                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-rose-500 to-pink-500 text-white">
                    @include('partials.icon', ['name' => 'restaurant', 'class' => 'h-3.5 w-3.5'])
                </span>
                <h2 class="font-semibold text-slate-900">{{ __('Restaurant Orders') }}</h2>
            </div>
            <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('By status, last 30 days.') }}</p>
            @if ($charts['restaurantOrdersByStatus']->isEmpty())
                <p class="flex h-48 items-center justify-center text-sm text-slate-400">{{ __('No orders in this period.') }}</p>
            @else
                <div class="h-48">
                    <canvas id="chart-restaurant-orders"></canvas>
                </div>
            @endif
        </div>
    @endif

    @if ($charts['repairShopEnabled'])
        <div class="rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
            <div class="mb-1 flex items-center gap-2">
                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-orange-500 to-red-500 text-white">
                    @include('partials.icon', ['name' => 'wrench', 'class' => 'h-3.5 w-3.5'])
                </span>
                <h2 class="font-semibold text-slate-900">{{ __('Repair Jobs') }}</h2>
            </div>
            <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('By status, last 30 days.') }}</p>
            @if ($charts['repairJobsByStatus']->isEmpty())
                <p class="flex h-48 items-center justify-center text-sm text-slate-400">{{ __('No jobs in this period.') }}</p>
            @else
                <div class="h-48">
                    <canvas id="chart-repair-jobs"></canvas>
                </div>
            @endif
        </div>
    @endif

    @if ($charts['coffeeShopEnabled'])
        <div class="rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
            <div class="mb-1 flex items-center gap-2">
                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-yellow-600 to-amber-500 text-white">
                    @include('partials.icon', ['name' => 'coffee', 'class' => 'h-3.5 w-3.5'])
                </span>
                <h2 class="font-semibold text-slate-900">{{ __('Loyalty Program') }}</h2>
            </div>
            <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('Top-ups vs. redemptions, last 30 days.') }}</p>
            @if ($charts['loyaltyTransactionsByType']->isEmpty())
                <p class="flex h-48 items-center justify-center text-sm text-slate-400">{{ __('No loyalty activity in this period.') }}</p>
            @else
                <div class="h-48">
                    <canvas id="chart-loyalty"></canvas>
                </div>
            @endif
        </div>
    @endif

    @if ($charts['payrollEnabled'])
        <div class="rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
            <div class="mb-1 flex items-center gap-2">
                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-indigo-500 to-violet-500 text-white">
                    @include('partials.icon', ['name' => 'payroll', 'class' => 'h-3.5 w-3.5'])
                </span>
                <h2 class="font-semibold text-slate-900">{{ __('Payroll') }}</h2>
            </div>
            <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('Gross vs. net, last 6 runs.') }}</p>
            @if (empty($charts['payrollTrend']['labels']))
                <p class="flex h-48 items-center justify-center text-sm text-slate-400">{{ __('No payroll runs yet.') }}</p>
            @else
                <div class="h-48">
                    <canvas id="chart-payroll"></canvas>
                </div>
            @endif
        </div>
    @endif

    @if ($charts['posEnabled'])
        <div class="rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
            <div class="mb-1 flex items-center gap-2">
                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-sky-500 to-blue-500 text-white">
                    @include('partials.icon', ['name' => 'pos', 'class' => 'h-3.5 w-3.5'])
                </span>
                <h2 class="font-semibold text-slate-900">{{ __('POS Sales') }}</h2>
            </div>
            <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('Last 7 days.') }}</p>
            @if (array_sum($charts['posSalesTrend']['sales']) <= 0)
                <p class="flex h-48 items-center justify-center text-sm text-slate-400">{{ __('No sales in this period.') }}</p>
            @else
                <div class="h-48">
                    <canvas id="chart-pos-sales"></canvas>
                </div>
            @endif
        </div>
    @endif

    @if ($charts['zatcaEnabled'])
        <div class="rounded-2xl border border-slate-100 bg-white p-6 shadow-card">
            <div class="mb-1 flex items-center gap-2">
                <span class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-emerald-500 to-teal-500 text-white">
                    @include('partials.icon', ['name' => 'zatca', 'class' => 'h-3.5 w-3.5'])
                </span>
                <h2 class="font-semibold text-slate-900">{{ __('ZATCA Submissions') }}</h2>
            </div>
            <p class="mb-4 ms-9 text-sm text-slate-500">{{ __('By status, last 30 days.') }}</p>
            @if ($charts['zatcaSubmissionsByStatus']->isEmpty())
                <p class="flex h-48 items-center justify-center text-sm text-slate-400">{{ __('No submissions in this period.') }}</p>
            @else
                <div class="h-48">
                    <canvas id="chart-zatca"></canvas>
                </div>
            @endif
        </div>
    @endif
</div>

<div class="@if (in_array('recent_invoices', $hiddenSections)) hidden @endif mt-5 overflow-hidden rounded-2xl border border-slate-100 bg-white shadow-card">
    <div class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
        <h2 class="font-semibold text-slate-900">{{ __('Recent invoices') }}</h2>
        <a href="{{ route('app.invoices.create') }}" class="flex items-center gap-1 text-sm font-semibold text-brand-700 hover:underline">
            @include('partials.icon', ['name' => 'plus', 'class' => 'h-3.5 w-3.5'])
            {{ __('New invoice') }}
        </a>
    </div>
    @if ($recentInvoices->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No invoices yet. Create your first invoice to get started.') }}</p>
    @else
        <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-slate-100 text-left text-slate-500">
                    <th class="px-6 py-3 font-medium">{{ __('Invoice') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Client') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Date') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Total') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($recentInvoices as $invoice)
                    <tr class="border-b border-slate-50 transition-colors last:border-0 hover:bg-slate-50">
                        <td class="px-6 py-3"><a href="{{ route('app.invoices.show', $invoice) }}" class="font-medium text-brand-700 hover:underline">{{ $invoice->invoice_number }}</a></td>
                        <td class="px-6 py-3">{{ $invoice->displayClientName() }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ \App\Support\PlatformFormat::date($invoice->issue_date) }}</td>
                        <td class="px-6 py-3 font-medium">{{ \App\Support\Money::format($invoice->total) }}</td>
                        <td class="px-6 py-3">@include('user.invoices.partials.status-badge', ['status' => $invoice->status, 'amountPaid' => $invoice->amount_paid])</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        </div>
    @endif
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const palette = ['#334e82', '#b8802c', '#10b981', '#64748b', '#7b9bcf', '#dc2626'];
    const gridColor = 'rgba(148, 163, 184, 0.15)';
    const commonScales = {
        x: { grid: { display: false }, ticks: { font: { size: 11 } } },
        y: { grid: { color: gridColor }, ticks: { font: { size: 11 } }, beginAtZero: true },
    };

    const salesPurchases = @json($charts['salesPurchases']);
    new Chart(document.getElementById('chart-sales-purchases'), {
        type: 'bar',
        data: {
            labels: salesPurchases.labels,
            datasets: [
                { label: @js(__('Sales')), data: salesPurchases.sales, backgroundColor: '#334e82', borderRadius: 6, maxBarThickness: 28 },
                { label: @js(__('Purchases')), data: salesPurchases.purchases, backgroundColor: '#b8802c', borderRadius: 6, maxBarThickness: 28 },
            ],
        },
        options: { responsive: true, maintainAspectRatio: false, scales: commonScales, plugins: { legend: { position: 'bottom' } } },
    });

    @if (array_sum($charts['paymentFlow']['received']) + array_sum($charts['paymentFlow']['sent']) > 0)
        const paymentFlow = @json($charts['paymentFlow']);
        new Chart(document.getElementById('chart-payment-flow'), {
            type: 'line',
            data: {
                labels: paymentFlow.labels,
                datasets: [
                    { label: @js(__('Received')), data: paymentFlow.received, borderColor: '#10b981', backgroundColor: 'rgba(16,185,129,0.12)', fill: true, tension: 0.35, pointRadius: 3 },
                    { label: @js(__('Sent')), data: paymentFlow.sent, borderColor: '#b8802c', backgroundColor: 'rgba(184,128,44,0.10)', fill: true, tension: 0.35, pointRadius: 3 },
                ],
            },
            options: { responsive: true, maintainAspectRatio: false, scales: commonScales, plugins: { legend: { position: 'bottom' } } },
        });
    @endif

    @if ($charts['topItems']->isNotEmpty())
        const topItems = @json($charts['topItems']);
        new Chart(document.getElementById('chart-top-items'), {
            type: 'doughnut',
            data: {
                labels: topItems.map(i => i.label),
                datasets: [{ data: topItems.map(i => i.total), backgroundColor: palette, borderWidth: 0 }],
            },
            options: { responsive: true, maintainAspectRatio: false, cutout: '65%', plugins: { legend: { position: 'bottom', labels: { boxWidth: 8, font: { size: 11 } } } } },
        });
    @endif

    @if ($charts['topCustomers']->isNotEmpty())
        const topCustomers = @json($charts['topCustomers']);
        new Chart(document.getElementById('chart-top-customers'), {
            type: 'pie',
            data: {
                labels: topCustomers.map(c => c.label),
                datasets: [{ data: topCustomers.map(c => c.total), backgroundColor: palette, borderWidth: 0 }],
            },
            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom', labels: { boxWidth: 8, font: { size: 11 } } } } },
        });
    @endif

    @if ($charts['machineryEnabled'])
        @if ($charts['machineryTopMachines']->isNotEmpty())
            const machineryTop = @json($charts['machineryTopMachines']);
            new Chart(document.getElementById('chart-machinery-top'), {
                type: 'bar',
                data: {
                    labels: machineryTop.map(m => m.label),
                    datasets: [
                        { label: @js(__('Revenue')), data: machineryTop.map(m => m.revenue), backgroundColor: '#10b981', borderRadius: 6, maxBarThickness: 28 },
                        { label: @js(__('Running cost')), data: machineryTop.map(m => m.cost), backgroundColor: '#b8802c', borderRadius: 6, maxBarThickness: 28 },
                    ],
                },
                options: { responsive: true, maintainAspectRatio: false, scales: commonScales, plugins: { legend: { position: 'bottom' } } },
            });
        @endif

        @if ($charts['machineryFleetStatus']->isNotEmpty())
            const fleetStatus = @json($charts['machineryFleetStatus']);
            new Chart(document.getElementById('chart-machinery-fleet-status'), {
                type: 'doughnut',
                data: {
                    labels: fleetStatus.map(s => s.label),
                    datasets: [{ data: fleetStatus.map(s => s.count), backgroundColor: palette, borderWidth: 0 }],
                },
                options: { responsive: true, maintainAspectRatio: false, cutout: '65%', plugins: { legend: { position: 'bottom', labels: { boxWidth: 8, font: { size: 11 } } } } },
            });
        @endif

        @if (array_sum($charts['machineryRevenueTrend']['revenue']) > 0)
            const machineryTrend = @json($charts['machineryRevenueTrend']);
            new Chart(document.getElementById('chart-machinery-revenue-trend'), {
                type: 'line',
                data: {
                    labels: machineryTrend.labels,
                    datasets: [
                        { label: @js(__('Revenue')), data: machineryTrend.revenue, borderColor: '#10b981', backgroundColor: 'rgba(16,185,129,0.12)', fill: true, tension: 0.35, pointRadius: 3 },
                    ],
                },
                options: { responsive: true, maintainAspectRatio: false, scales: commonScales, plugins: { legend: { position: 'bottom' } } },
            });
        @endif
    @endif

    @if ($charts['projectCashFlowEnabled'] && $charts['projectCashFlowTopProjects']->isNotEmpty())
        const projectCashFlow = @json($charts['projectCashFlowTopProjects']);
        new Chart(document.getElementById('chart-project-cash-flow'), {
            type: 'bar',
            data: {
                labels: projectCashFlow.map(p => p.label),
                datasets: [
                    { label: @js(__('Revenue')), data: projectCashFlow.map(p => p.revenue), backgroundColor: '#10b981', borderRadius: 6, maxBarThickness: 28 },
                    { label: @js(__('Costs')), data: projectCashFlow.map(p => p.costs), backgroundColor: '#b8802c', borderRadius: 6, maxBarThickness: 28 },
                ],
            },
            options: { responsive: true, maintainAspectRatio: false, scales: commonScales, plugins: { legend: { position: 'bottom' } } },
        });
    @endif

    @if ($charts['restaurantEnabled'] && $charts['restaurantOrdersByStatus']->isNotEmpty())
        const restaurantOrders = @json($charts['restaurantOrdersByStatus']);
        new Chart(document.getElementById('chart-restaurant-orders'), {
            type: 'doughnut',
            data: {
                labels: restaurantOrders.map(s => s.label),
                datasets: [{ data: restaurantOrders.map(s => s.count), backgroundColor: palette, borderWidth: 0 }],
            },
            options: { responsive: true, maintainAspectRatio: false, cutout: '65%', plugins: { legend: { position: 'bottom', labels: { boxWidth: 8, font: { size: 11 } } } } },
        });
    @endif

    @if ($charts['repairShopEnabled'] && $charts['repairJobsByStatus']->isNotEmpty())
        const repairJobs = @json($charts['repairJobsByStatus']);
        new Chart(document.getElementById('chart-repair-jobs'), {
            type: 'bar',
            data: {
                labels: repairJobs.map(s => s.label),
                datasets: [{ data: repairJobs.map(s => s.count), backgroundColor: palette, borderRadius: 6, maxBarThickness: 24 }],
            },
            options: {
                indexAxis: 'y',
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { x: { grid: { color: gridColor }, ticks: { font: { size: 11 }, precision: 0 }, beginAtZero: true }, y: { grid: { display: false }, ticks: { font: { size: 11 } } } },
            },
        });
    @endif

    @if ($charts['coffeeShopEnabled'] && $charts['loyaltyTransactionsByType']->isNotEmpty())
        const loyalty = @json($charts['loyaltyTransactionsByType']);
        new Chart(document.getElementById('chart-loyalty'), {
            type: 'doughnut',
            data: {
                labels: loyalty.map(t => t.label),
                datasets: [{ data: loyalty.map(t => t.amount), backgroundColor: palette, borderWidth: 0 }],
            },
            options: { responsive: true, maintainAspectRatio: false, cutout: '65%', plugins: { legend: { position: 'bottom', labels: { boxWidth: 8, font: { size: 11 } } } } },
        });
    @endif

    @if ($charts['payrollEnabled'] && ! empty($charts['payrollTrend']['labels']))
        const payrollTrend = @json($charts['payrollTrend']);
        new Chart(document.getElementById('chart-payroll'), {
            type: 'bar',
            data: {
                labels: payrollTrend.labels,
                datasets: [
                    { label: @js(__('Gross')), data: payrollTrend.gross, backgroundColor: '#64748b', borderRadius: 6, maxBarThickness: 24 },
                    { label: @js(__('Net')), data: payrollTrend.net, backgroundColor: '#10b981', borderRadius: 6, maxBarThickness: 24 },
                ],
            },
            options: { responsive: true, maintainAspectRatio: false, scales: commonScales, plugins: { legend: { position: 'bottom' } } },
        });
    @endif

    @if ($charts['posEnabled'] && array_sum($charts['posSalesTrend']['sales']) > 0)
        const posSales = @json($charts['posSalesTrend']);
        new Chart(document.getElementById('chart-pos-sales'), {
            type: 'line',
            data: {
                labels: posSales.labels,
                datasets: [{ label: @js(__('Sales')), data: posSales.sales, borderColor: '#334e82', backgroundColor: 'rgba(51,78,130,0.12)', fill: true, tension: 0.35, pointRadius: 3 }],
            },
            options: { responsive: true, maintainAspectRatio: false, scales: commonScales, plugins: { legend: { display: false } } },
        });
    @endif

    @if ($charts['zatcaEnabled'] && $charts['zatcaSubmissionsByStatus']->isNotEmpty())
        const zatcaSubmissions = @json($charts['zatcaSubmissionsByStatus']);
        new Chart(document.getElementById('chart-zatca'), {
            type: 'doughnut',
            data: {
                labels: zatcaSubmissions.map(s => s.label),
                datasets: [{ data: zatcaSubmissions.map(s => s.count), backgroundColor: palette, borderWidth: 0 }],
            },
            options: { responsive: true, maintainAspectRatio: false, cutout: '65%', plugins: { legend: { position: 'bottom', labels: { boxWidth: 8, font: { size: 11 } } } } },
        });
    @endif
});
</script>
@endsection
