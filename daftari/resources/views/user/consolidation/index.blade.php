@extends('layouts.app')

@section('title', __('Consolidation'))

@section('content')
@php($input = 'mt-1 rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 text-sm')
@php($fmt = fn ($v) => number_format((float) $v, 2))
<p class="text-sm text-slate-500 mb-6">{{ __('Combine several companies\' results into one report. Each company\'s owner opts in by entering the group code — the group owner then sees only summary totals (revenue, expenses, assets, liabilities, equity), never individual transactions.') }}</p>

@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

@if (! $group)
    <div class="grid sm:grid-cols-2 gap-6">
        <form method="POST" action="{{ route('app.consolidation.store') }}" class="bg-white rounded-xl border border-slate-100 p-6 space-y-3">@csrf
            <h3 class="font-semibold text-slate-900">{{ __('Create a group') }}</h3>
            <input name="name" required maxlength="120" placeholder="{{ __('Group name') }}" class="{{ $input }} w-full">
            <button class="rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Create group') }}</button>
        </form>
        <form method="POST" action="{{ route('app.consolidation.join') }}" class="bg-white rounded-xl border border-slate-100 p-6 space-y-3">@csrf
            <h3 class="font-semibold text-slate-900">{{ __('Join a group') }}</h3>
            <input name="join_code" required maxlength="16" placeholder="{{ __('Group code') }}" class="{{ $input }} w-full">
            <p class="text-xs text-slate-400">{{ __('Joining lets the group\'s owner company see this company\'s summary totals. You can leave at any time.') }}</p>
            <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:border-slate-300">{{ __('Join group') }}</button>
        </form>
    </div>
@else
    <div class="bg-white rounded-xl border border-slate-100 p-6 mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h3 class="font-semibold text-slate-900">{{ $group->name }}</h3>
            <p class="text-sm text-slate-500">{{ $group->members->count() }} {{ __('companies') }}
                @if ($isGroupOwner) · {{ __('Join code') }}: <span class="font-mono font-semibold text-slate-800">{{ $group->join_code }}</span> @endif</p>
        </div>
        <form method="POST" action="{{ route('app.consolidation.leave') }}" data-confirm="{{ $isGroupOwner ? __('Dissolve this group? All companies are removed from it.') : __('Leave this group? Its owner will no longer see your totals.') }}">@csrf
            <button class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50">{{ $isGroupOwner ? __('Dissolve group') : __('Leave group') }}</button>
        </form>
    </div>

    @if ($isGroupOwner && $report)
        <form method="GET" class="bg-white rounded-xl border border-slate-100 p-4 mb-6 flex flex-wrap items-end gap-3">
            <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('From') }}</label><input type="date" name="from" value="{{ $from->toDateString() }}" class="{{ $input }}"></div>
            <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('To') }}</label><input type="date" name="to" value="{{ $to->toDateString() }}" class="{{ $input }}"></div>
            <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Inter-company sales (eliminate)') }}</label><input type="number" step="0.01" min="0" name="ic_sales" value="{{ request('ic_sales', 0) }}" class="{{ $input }} w-40"></div>
            <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Inter-company balances (eliminate)') }}</label><input type="number" step="0.01" min="0" name="ic_balances" value="{{ request('ic_balances', 0) }}" class="{{ $input }} w-40"></div>
            <button class="rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Run') }}</button>
        </form>

        @foreach ($report['excluded'] as $skipped)
            <div class="mb-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-700">{{ __(':name reports in :currency, not :base — left out of the totals.', ['name' => $skipped->name, 'currency' => $skipped->currency, 'base' => $company->currency]) }}</div>
        @endforeach

        <div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium"></th>
                    @foreach ($report['rows'] as $row)<th class="px-6 py-3 font-medium text-end">{{ $row['company']->name }}</th>@endforeach
                    <th class="px-6 py-3 font-semibold text-end text-slate-800">{{ __('Consolidated') }}</th>
                </tr></thead>
                <tbody>
                    @foreach (['revenue' => __('Revenue'), 'expenses' => __('Expenses'), 'netIncome' => __('Net income'), 'assets' => __('Total assets'), 'liabilities' => __('Total liabilities'), 'equity' => __('Equity (capital & reserves)'), 'retained' => __('Retained earnings (profit to date)')] as $key => $label)
                        <tr class="border-b border-slate-50 last:border-0 {{ in_array($key, ['netIncome', 'assets']) ? 'border-t border-slate-200' : '' }}">
                            <td class="px-6 py-2 font-medium text-slate-700">{{ $label }}</td>
                            @foreach ($report['rows'] as $row)<td class="px-6 py-2 text-end">{{ $fmt($row[$key]) }}</td>@endforeach
                            <td class="px-6 py-2 text-end font-semibold">{{ $fmt($report['combined'][$key]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs text-slate-400">{{ __('Totals come straight from each company\'s ledger. Inter-company amounts are not detected automatically — enter them above to remove them from both sides.') }}</p>
    @endif
@endif
@endsection
