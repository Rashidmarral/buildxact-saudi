@extends('layouts.app')

@section('title', __('Ledger'))

@section('content')
@include('user.accounting.partials.tabs')

<div class="flex items-start justify-between mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Account Ledger') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Every journal line posted to a single account, with a running balance. For every account at once, see the') }} <a href="{{ route('app.reports.general-ledger') }}" class="text-brand-700 hover:underline">{{ __('General Ledger report') }}</a>.</p>
    </div>
    @if ($account)
        <div class="flex items-center gap-2 shrink-0">
            <a href="{{ route('app.ledger.index', array_merge(request()->query(), ['export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download CSV') }}</a>
            <a href="{{ route('app.ledger.index', array_merge(request()->query(), ['export' => 'pdf'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download PDF') }}</a>
        </div>
    @endif
</div>

<form method="GET" class="bg-white rounded-xl border border-slate-100 p-4 mb-6 flex flex-wrap items-center gap-3">
    <select name="account_id" onchange="this.form.submit()" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500 min-w-[16rem]">
        @foreach ($accounts as $acc)
            <option value="{{ $acc->id }}" @selected($account && $account->id === $acc->id)>{{ $acc->label() }}</option>
        @endforeach
    </select>
    <input type="date" name="from" value="{{ request('from') }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
    <span class="text-slate-400 text-sm">{{ __('to') }}</span>
    <input type="date" name="to" value="{{ request('to') }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
    <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Filter') }}</button>
</form>

@if ($account && ($usingDefaultRange ?? false))
    {{--
        "gets progressively slower... the one page a user is most
        likely to open on their busiest account" — showing the current
        fiscal year by default (rather than every line this account has
        ever posted) is what keeps this bounded; this makes that default
        visible instead of silently hiding older history with no
        explanation, and offers a one-click way past it when it's
        genuinely needed.
    --}}
    <div class="mb-6 rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600 flex items-center justify-between flex-wrap gap-2">
        <span>{{ __('Showing the current fiscal year (:from to :to) by default.', ['from' => $from, 'to' => $to]) }}</span>
        <a href="{{ route('app.ledger.index', ['account_id' => $account->id, 'from' => optional($company->books_start_date)->toDateString() ?? '2000-01-01']) }}" class="font-semibold text-brand-700 hover:underline">{{ __('View full history') }}</a>
    </div>
@endif

@if ($account)
    <div class="bg-white rounded-xl border border-slate-100">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="px-5 py-3 font-medium">{{ __('Date') }}</th>
                    <th class="px-5 py-3 font-medium">{{ __('Entry') }}</th>
                    <th class="px-5 py-3 font-medium">{{ __('Description') }}</th>
                    <th class="px-5 py-3 font-medium text-end">{{ __('Debit') }}</th>
                    <th class="px-5 py-3 font-medium text-end">{{ __('Credit') }}</th>
                    <th class="px-5 py-3 font-medium text-end">{{ __('Balance') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr class="border-b border-slate-50 text-slate-400 italic">
                    <td class="px-5 py-3" colspan="5">{{ __('Opening balance') }}</td>
                    <td class="px-5 py-3 text-end">{{ number_format($openingBalance, 2) }}</td>
                </tr>
                @forelse ($lines as $line)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-5 py-3 text-slate-500">{{ $line->journalEntry->entry_date->format('Y-m-d') }}</td>
                        <td class="px-5 py-3"><a href="{{ route('app.journals.show', $line->journalEntry) }}" class="text-brand-700 hover:underline">{{ $line->journalEntry->entry_number }}</a></td>
                        <td class="px-5 py-3">{{ $line->journalEntry->description }}</td>
                        <td class="px-5 py-3 text-end">{{ $line->debit > 0 ? number_format($line->debit, 2) : '' }}</td>
                        <td class="px-5 py-3 text-end">{{ $line->credit > 0 ? number_format($line->credit, 2) : '' }}</td>
                        <td class="px-5 py-3 text-end font-medium">{{ number_format($line->running_balance, 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-10 text-center text-slate-400">{{ __('No activity on this account yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@else
    <div class="bg-white rounded-xl border border-slate-100 px-6 py-16 text-center text-sm text-slate-400">{{ __('Add an account to the chart of accounts to see its ledger here.') }}</div>
@endif
@endsection
