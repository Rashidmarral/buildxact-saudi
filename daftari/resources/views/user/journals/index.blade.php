@extends('layouts.app')

@section('title', __('Journals'))

@section('content')
@include('user.partials.saved-views')
@include('user.accounting.partials.tabs')

<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Journal Entries') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Every posting made by invoices, bills, payments, and adjustments.') }}</p>
    </div>
    <div class="flex items-center gap-2">
        <a href="{{ route('app.journals.index', array_merge(request()->query(), ['export' => 'csv'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download CSV') }}</a>
        <a href="{{ route('app.journals.index', array_merge(request()->query(), ['export' => 'pdf'])) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download PDF') }}</a>
        <a href="{{ route('app.journals.import') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Import CSV') }}</a>
        <a href="{{ route('app.journals.pending.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Pending approvals') }}</a>
        <a href="{{ route('app.recurring-journal-entries.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Recurring entries') }}</a>
        <a href="{{ route('app.amortization-schedules.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Prepaid & deferred') }}</a>
        <a href="{{ route('app.journals.manual.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New manual entry') }}</a>
    </div>
</div>

<form method="GET" class="bg-white rounded-xl border border-slate-100 p-4 mb-6 flex flex-wrap items-center gap-3">
    {{-- Preserves whichever column sort is active across a filter change — otherwise submitting this form would silently reset it to the default date-descending order. --}}
    <input type="hidden" name="sort" value="{{ request('sort') }}">
    <input type="hidden" name="direction" value="{{ request('direction') }}">
    <input type="hidden" name="search" value="{{ request('search') }}">
    <select name="source_type" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        <option value="">{{ __('All sources') }}</option>
        @foreach ($sourceTypes as $type)
            <option value="{{ $type }}" @selected(request('source_type') === $type)>{{ ucfirst(str_replace('_', ' ', $type)) }}</option>
        @endforeach
    </select>
    <input type="date" name="from" value="{{ request('from') }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
    <span class="text-slate-400 text-sm">{{ __('to') }}</span>
    <input type="date" name="to" value="{{ request('to') }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
    <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Filter') }}</button>
</form>

@php
    // Clicking a column header toggles asc/desc on that column, defaulting
    // to asc the first time a different column is picked — lets a user
    // find, say, the largest entry or everything from one source without
    // paging through the whole (date-descending) list by hand.
    $sort = request('sort', 'entry_date');
    $direction = request('direction') === 'asc' ? 'asc' : 'desc';
    $sortUrl = fn (string $field) => route('app.journals.index', array_merge(request()->query(), [
        'sort' => $field,
        'direction' => ($sort === $field && $direction === 'asc') ? 'desc' : 'asc',
    ]));
    $sortArrow = fn (string $field) => $sort === $field ? ($direction === 'asc' ? '▲' : '▼') : '';
@endphp

<x-list-toolbar :server-search="true">
<div class="bg-white rounded-xl border border-slate-100">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-5 py-3 font-medium"><a href="{{ $sortUrl('entry_number') }}" class="inline-flex items-center gap-1 hover:text-slate-700">{{ __('Entry') }} <span class="text-[10px] text-slate-400 w-2.5">{{ $sortArrow('entry_number') }}</span></a></th>
                <th class="px-5 py-3 font-medium"><a href="{{ $sortUrl('entry_date') }}" class="inline-flex items-center gap-1 hover:text-slate-700">{{ __('Date') }} <span class="text-[10px] text-slate-400 w-2.5">{{ $sortArrow('entry_date') }}</span></a></th>
                <th class="px-5 py-3 font-medium">{{ __('Description') }}</th>
                <th class="px-5 py-3 font-medium"><a href="{{ $sortUrl('source_type') }}" class="inline-flex items-center gap-1 hover:text-slate-700">{{ __('Source') }} <span class="text-[10px] text-slate-400 w-2.5">{{ $sortArrow('source_type') }}</span></a></th>
                <th class="px-5 py-3 font-medium text-end"><a href="{{ $sortUrl('total_debit') }}" class="inline-flex items-center justify-end gap-1 hover:text-slate-700">{{ __('Amount') }} <span class="text-[10px] text-slate-400 w-2.5">{{ $sortArrow('total_debit') }}</span></a></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($entries as $entry)
                <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                    <td class="px-5 py-3"><a href="{{ route('app.journals.show', $entry) }}" class="font-semibold text-brand-700 hover:underline">{{ $entry->entry_number }}</a></td>
                    <td class="px-5 py-3 text-slate-500">{{ $entry->entry_date->format('Y-m-d') }}</td>
                    <td class="px-5 py-3">{{ $entry->description }}</td>
                    <td class="px-5 py-3 text-slate-500">{{ ucfirst(str_replace('_', ' ', $entry->source_type ?? '—')) }}</td>
                    <td class="px-5 py-3 text-end">{{ \App\Support\Money::format($entry->total_debit) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-5 py-10 text-center text-slate-400">{{ __('No journal entries yet — they appear automatically as invoices, bills, and payments are recorded.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
</x-list-toolbar>
<div class="mt-4">@include('partials.pagination', ['paginator' => $entries])</div>
@endsection
