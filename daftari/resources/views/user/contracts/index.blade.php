@extends('layouts.app')

@section('title', __('Contracts'))

@section('content')
@php($tabs = ['all' => __('All'), 'active' => __('Active'), 'expiring' => __('Ending soon'), 'expired' => __('Expired'), 'ended' => __('Ended')])
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-xl font-bold text-slate-900">{{ __('Contracts') }}</h1>
    <a href="{{ route('app.contracts.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('New contract') }}</a>
</div>

<div class="mb-4 flex flex-wrap items-center gap-2">
    @foreach ($tabs as $key => $label)
        <a href="{{ route('app.contracts.index', array_filter(['filter' => $key, 'kind' => $kind, 'q' => $search])) }}" class="rounded-full px-3 py-1 text-xs font-semibold {{ $filter === $key ? 'bg-brand-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200' }}">{{ $label }}</a>
    @endforeach
    <form method="GET" class="ms-auto flex items-center gap-2">
        <input type="hidden" name="filter" value="{{ $filter }}">
        <select name="kind" onchange="this.form.submit()" class="rounded-lg border border-slate-200 text-xs">
            <option value="">{{ __('All types') }}</option>
            @foreach (['customer' => __('Customer'), 'supplier' => __('Supplier'), 'other' => __('Other')] as $k => $l)<option value="{{ $k }}" @selected($kind === $k)>{{ $l }}</option>@endforeach
        </select>
        <input type="search" name="q" value="{{ $search }}" placeholder="{{ __('Search') }}" class="rounded-lg border border-slate-200 text-xs">
    </form>
</div>

<div class="overflow-x-auto rounded-xl border border-slate-100 bg-white">
    <table class="w-full text-sm">
        <thead><tr class="border-b border-slate-100 bg-slate-50/60 text-slate-500">
            <th class="px-4 py-3 text-start font-medium">{{ __('Contract') }}</th>
            <th class="px-4 py-3 text-start font-medium">{{ __('With') }}</th>
            <th class="px-4 py-3 text-start font-medium">{{ __('Type') }}</th>
            <th class="px-4 py-3 text-start font-medium">{{ __('Starts') }}</th>
            <th class="px-4 py-3 text-start font-medium">{{ __('Ends') }}</th>
            <th class="px-4 py-3 text-end font-medium">{{ __('Value') }}</th>
            <th class="px-4 py-3 text-start font-medium">{{ __('Status') }}</th>
            <th></th>
        </tr></thead>
        <tbody>
        @forelse ($contracts as $c)
            @php($life = $c->lifecycle())
            <tr class="border-b border-slate-50">
                <td class="px-4 py-3"><a href="{{ route('app.contracts.edit', $c) }}" class="font-medium text-slate-900 hover:underline">{{ $c->title }}</a>@if ($c->reference)<div class="text-xs text-slate-400">{{ $c->reference }}</div>@endif</td>
                <td class="px-4 py-3">{{ $c->counterpartyName() }}</td>
                <td class="px-4 py-3">{{ ['customer' => __('Customer'), 'supplier' => __('Supplier'), 'other' => __('Other')][$c->kind] }}</td>
                <td class="px-4 py-3 tabular-nums">{{ $c->start_date->format('Y-m-d') }}</td>
                <td class="px-4 py-3 tabular-nums">{{ $c->end_date?->format('Y-m-d') ?? __('Open-ended') }}@if ($life === 'expiring')<div class="text-xs text-amber-600">{{ __(':n day(s) left', ['n' => $c->daysLeft()]) }}</div>@endif</td>
                <td class="px-4 py-3 text-end tabular-nums">{{ $c->value !== null ? number_format((float) $c->value, 2) : '—' }}</td>
                <td class="px-4 py-3">
                    <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ ['active' => 'bg-green-100 text-green-700', 'expiring' => 'bg-amber-100 text-amber-700', 'expired' => 'bg-red-100 text-red-700', 'ended' => 'bg-slate-100 text-slate-500'][$life] }}">{{ ['active' => __('Active'), 'expiring' => __('Ending soon'), 'expired' => __('Expired'), 'ended' => __('Ended')][$life] }}</span>
                    @if ($c->auto_renews)<span class="ms-1 text-xs text-slate-400">{{ __('auto-renews') }}</span>@endif
                </td>
                <td class="px-4 py-3 text-end"><form method="POST" action="{{ route('app.contracts.destroy', $c) }}" data-confirm="{{ __('Delete this contract?') }}">@csrf @method('DELETE')<button class="text-xs font-semibold text-red-600 hover:underline">{{ __('Delete') }}</button></form></td>
            </tr>
        @empty
            <tr><td colspan="8" class="px-4 py-8 text-center text-slate-500">{{ __('No contracts yet.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@if ($paginated)<div class="mt-4">{{ $contracts->links() }}</div>@endif
@endsection
