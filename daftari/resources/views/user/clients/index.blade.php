@extends('layouts.app')

@section('title', __('Clients'))

@section('content')
@include('user.partials.saved-views')
@php($canSeeStatements = app(\App\Services\Features\FeatureAccessService::class)->enabled(auth()->user()->company, 'client_statements'))
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <p class="text-sm text-slate-500">{{ __('Manage the clients you invoice.') }}</p>
    <div class="flex items-center gap-2">
        <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
        @if (auth()->user()->isOwner())<a href="{{ route('app.merge.show', 'client') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Merge duplicates') }}</a>@endif
        <a href="{{ route('app.clients.import') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Import CSV') }}</a>
        <a href="{{ route('app.clients.pipeline') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Pipeline') }}</a>
        <a href="{{ route('app.clients.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New client') }}</a>
    </div>
</div>

@if ($clients->isEmpty())
    <div class="bg-white rounded-xl border border-slate-100">
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No clients yet.') }}</p>
    </div>
@else
    <div x-data="bulkSelect()">
        @include('user.partials.bulk-actions-toolbar', [
            'formId' => 'bulk-clients',
            'exportRoute' => route('app.clients.bulk-export'),
            'destroyRoute' => route('app.clients.bulk-destroy'),
            'destroyLabel' => __('Delete selected'),
            'destroyConfirm' => __('Delete the selected clients? Clients with invoices or quotations on file will be skipped.'),
            'extraActions' => [['route' => route('app.clients.bulk-edit'), 'label' => __('Bulk edit')]],
        ])

        <x-list-toolbar :server-search="true" tag-type="client">
        <div class="bg-white rounded-xl border border-slate-100">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-slate-500 border-b border-slate-100">
                        <th class="w-10 px-6 py-3"><input type="checkbox" :checked="allChecked" @change="toggleAll($event.target.checked)"></th>
                        <th class="px-6 py-3 font-medium">{{ __('Code') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Name') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('VAT number') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Email') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Phone') }}</th>
                        <th class="px-6 py-3 font-medium text-end">{{ __('Outstanding') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Next follow-up') }}</th>
                        <th class="px-6 py-3"></th>
                    </tr>
                </thead>
                <tbody x-ref="rows">
                    @foreach ($clients as $client)
                        <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50" data-row-id="{{ $client->id }}">
                            <td class="px-6 py-3"><input type="checkbox" :checked="selected.includes('{{ $client->id }}')" @change="toggleOne('{{ $client->id }}', $event.target.checked)"></td>
                            <td class="px-6 py-3 text-slate-400 font-mono text-xs">{{ $client->client_code }}</td>
                            <td class="px-6 py-3 font-medium text-slate-800">
                                <a href="{{ route('app.clients.show', $client) }}" class="hover:text-brand-700 hover:underline">{{ $client->display_name }}</a>
                                <span class="ms-1 text-xs text-slate-400">({{ $client->type === 'individual' ? __('Individual') : __('Company') }})</span>
                            </td>
                            <td class="px-6 py-3 text-slate-500">{{ $client->vat_number ?: '—' }}</td>
                            <td class="px-6 py-3 text-slate-500">{{ $client->email ?: '—' }}</td>
                            <td class="px-6 py-3 text-slate-500">{{ $client->phone ?: '—' }}</td>
                            <td class="px-6 py-3 text-end {{ ($outstanding[$client->id] ?? 0) > 0.004 ? 'font-medium text-slate-800' : 'text-slate-300' }}">{{ ($outstanding[$client->id] ?? 0) > 0.004 ? \App\Support\Money::format($outstanding[$client->id]) : '—' }}</td>
                            <td class="px-6 py-3">
                                @if ($client->next_follow_up_date)
                                    <span class="{{ $client->next_follow_up_date->isPast() ? 'text-red-600 font-medium' : 'text-slate-500' }}">{{ $client->next_follow_up_date->format('Y-m-d') }}</span>
                                @else
                                    <span class="text-slate-300">—</span>
                                @endif
                            </td>
                            <td class="px-6 py-3">
                                <x-row-actions>
                                    @if ($canSeeStatements)
                                        <x-icon-button menu href="{{ route('app.client-statements.show', $client) }}" icon="eye" title="{{ __('Statement') }}" />
                                    @endif
                                    <x-icon-button menu href="{{ route('app.clients.show', $client) }}" icon="eye" title="{{ __('Overview') }}" />
                                    <x-icon-button menu href="{{ route('app.clients.edit', $client) }}" icon="pencil" title="{{ __('Edit') }}" />
                                    <form method="POST" action="{{ route('app.clients.destroy', $client) }}" data-confirm="{{ __('Delete this client?') }}">
                                        @csrf @method('DELETE')
                                        <x-icon-button menu type="submit" icon="trash" color="red" title="{{ __('Delete') }}" />
                                    </form>
                                </x-row-actions>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        </x-list-toolbar>
    </div>
@endif

@include('partials.pagination', ['paginator' => $clients])
@endsection
