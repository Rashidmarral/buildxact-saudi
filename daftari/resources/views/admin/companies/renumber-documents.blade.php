@extends('layouts.admin')

@section('title', __('Renumber documents — :name', ['name' => $company->name]))

@section('content')

<div class="flex items-start justify-between mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Renumber documents — :name', ['name' => $company->name]) }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Resequences each selected category so the earliest dated record becomes number 1, the next number 2, and so on. Nothing is deleted — only the number shown on each document changes.') }}</p>
    </div>
    <a href="{{ route('admin.companies.show', $company) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
</div>

@if (session('status'))
    <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>
@endif

<div class="mb-6 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 space-y-1">
    <p>{{ __('Worth reading before using this:') }}</p>
    <ul class="list-disc ps-5 space-y-1">
        <li>{{ __('Invoices, Credit Notes, and Debit Notes are never offered here — their numbers can already be reported to ZATCA, and changing one after the fact would permanently mismatch what the tax authority has on file.') }}</li>
        <li>{{ __('A document already printed, emailed, or referenced elsewhere under its current number will show a different number after this runs. Make sure nothing depends on the old one before continuing.') }}</li>
        <li>{{ __('There is no undo. Take a database backup first if there is any doubt.') }}</li>
    </ul>
</div>

<div x-data="{
    selected: {},
    confirmName: '',
    get selectedCount() { return Object.values(this.selected).filter(Boolean).length },
    toggleAll(value) {
        @foreach ($previews as $key => $preview)
            this.selected['{{ $key }}'] = value && {{ $preview['out_of_order'] }} > 0;
        @endforeach
    },
}" class="bg-white rounded-xl border border-slate-100 p-6">
    <form method="POST" action="{{ route('admin.companies.renumber-documents.execute', $company) }}" @submit="if (selectedCount === 0 || confirmName !== @js($company->name)) $event.preventDefault()">
        @csrf

        <div class="flex items-center justify-between mb-4">
            <h3 class="font-semibold text-slate-900">{{ __('Select what to renumber') }}</h3>
            <div class="flex items-center gap-3 text-sm">
                <button type="button" class="text-brand-700 hover:underline" @click="toggleAll(true)">{{ __('Select all out of order') }}</button>
                <button type="button" class="text-slate-500 hover:underline" @click="toggleAll(false)">{{ __('Clear') }}</button>
            </div>
        </div>

        <div class="grid sm:grid-cols-2 gap-x-6 gap-y-2 mb-6">
            @foreach ($previews as $key => $preview)
                @php $total = $preview['rows']->count(); @endphp
                <label class="flex items-center justify-between gap-3 rounded-lg border border-slate-100 px-3 py-2 {{ $total === 0 ? 'opacity-50' : 'hover:border-slate-200' }}">
                    <span class="flex items-center gap-2">
                        <input
                            type="checkbox"
                            name="categories[]"
                            value="{{ $key }}"
                            x-model="selected['{{ $key }}']"
                            {{ $total === 0 ? 'disabled' : '' }}
                        >
                        <span class="text-sm text-slate-700">{{ $preview['label'] }}</span>
                    </span>
                    <span class="text-xs text-right">
                        @if ($total === 0)
                            <span class="text-slate-300">{{ __('No records') }}</span>
                        @elseif ($preview['out_of_order'] === 0)
                            <span class="font-semibold text-emerald-600">{{ __('Already in order (:count)', ['count' => $total]) }}</span>
                        @else
                            <span class="font-semibold text-amber-600">{{ __(':changed of :total out of order', ['changed' => $preview['out_of_order'], 'total' => $total]) }}</span>
                        @endif
                    </span>
                </label>
            @endforeach
        </div>

        @foreach ($previews as $key => $preview)
            @continue($preview['out_of_order'] === 0)
            <details class="mb-3 rounded-lg border border-slate-100">
                <summary class="cursor-pointer px-3 py-2 text-sm font-medium text-slate-700">{{ __('Preview :label', ['label' => $preview['label']]) }}</summary>
                <div class="overflow-x-auto border-t border-slate-100">
                    <table class="w-full text-xs">
                        <thead>
                            <tr class="text-left text-slate-400 border-b border-slate-50">
                                <th class="px-3 py-1.5 font-medium">{{ __('Date') }}</th>
                                <th class="px-3 py-1.5 font-medium">{{ __('Current number') }}</th>
                                <th class="px-3 py-1.5 font-medium">{{ __('New number') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($preview['rows'] as $row)
                                <tr class="border-b border-slate-50 last:border-0 {{ $row['changed'] ? '' : 'text-slate-400' }}">
                                    <td class="px-3 py-1.5">{{ optional($row['date'])->format('Y-m-d') }}</td>
                                    <td class="px-3 py-1.5 tabular-nums">{{ $row['old_number'] }}</td>
                                    <td class="px-3 py-1.5 tabular-nums {{ $row['changed'] ? 'font-semibold text-amber-700' : '' }}">{{ $row['new_number'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endforeach

        <div class="mt-6 pt-6 border-t border-slate-100">
            <label class="block text-sm font-medium text-slate-700 mb-1">
                {{ __('Type the company name to confirm: :name', ['name' => $company->name]) }}
            </label>
            <input
                type="text"
                name="confirm_name"
                x-model="confirmName"
                class="w-full max-w-md rounded-lg border border-slate-200 text-sm focus:border-amber-500 focus:ring-amber-500"
                autocomplete="off"
            >
            @error('confirm_name')
                <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
            @enderror

            <button
                type="submit"
                class="mt-4 inline-flex rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700 disabled:opacity-40 disabled:cursor-not-allowed"
                :disabled="selectedCount === 0 || confirmName !== @js($company->name)"
            >
                <span x-text="selectedCount > 0 ? '{{ __('Renumber') }} ' + selectedCount + ' {{ __('selected categories') }}' : '{{ __('Select at least one category') }}'"></span>
            </button>
        </div>
    </form>
</div>
@endsection
