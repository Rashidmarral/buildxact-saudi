@extends('layouts.app')

@section('title', __('Data & privacy'))

@section('content')
<div class="max-w-4xl space-y-6">
    <div>
        <h1 class="text-lg font-semibold text-slate-900">{{ __('Data & privacy') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Tools for the Saudi Personal Data Protection Law: take a copy of everything the company holds, and answer a person\'s request to see or erase their data.') }}</p>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <h2 class="font-semibold text-slate-900">{{ __('Export all company data') }}</h2>
        <p class="text-sm text-slate-500 mt-1 mb-4">{{ __('A ZIP with one spreadsheet (CSV) per table — customers, suppliers, invoices and their lines, bills, journals, employees and more. Passwords, tokens and signing keys are never included. Large companies may take a minute.') }}</p>
        <form method="POST" action="{{ route('app.settings.privacy.export') }}">
            @csrf
            <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Download ZIP') }}</button>
        </form>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <h2 class="font-semibold text-slate-900">{{ __('A person\'s data request') }}</h2>
        <p class="text-sm text-slate-500 mt-1 mb-4">{{ __('Find the customer, supplier or employee, then download everything held about them or anonymise their profile.') }}</p>
        <form method="GET" class="flex flex-wrap items-end gap-3">
            <select name="type" class="rounded-lg border border-slate-200 text-sm">
                @foreach (['client' => __('Customer'), 'supplier' => __('Supplier'), 'employee' => __('Employee')] as $k => $label)<option value="{{ $k }}" @selected($type === $k)>{{ $label }}</option>@endforeach
            </select>
            <input type="search" name="q" value="{{ $q }}" placeholder="{{ __('Name, email, phone or ID number') }}" class="min-w-64 flex-1 rounded-lg border border-slate-200 text-sm">
            <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Search') }}</button>
        </form>

        @if ($q !== '')
            <div class="mt-4 divide-y divide-slate-100">
                @forelse ($results as $p)
                    <div class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div>
                            <p class="text-sm font-medium text-slate-800">{{ $people->label($p) }} @if ($p->anonymised_at)<span class="ms-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-500">{{ __('Anonymised') }}</span>@endif</p>
                            <p class="text-xs text-slate-400">{{ $p->email ?: ($p->mobile ?? $p->phone ?? '—') }}</p>
                        </div>
                        <div class="flex gap-2">
                            <a href="{{ route('app.settings.privacy.person-export', [$type, $p->id]) }}" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Download their data') }}</a>
                            @unless ($p->anonymised_at)
                                <form method="POST" action="{{ route('app.settings.privacy.person-erase', [$type, $p->id]) }}" data-confirm="{{ __('Anonymise this person? Their name, contact details, ID numbers and notes are removed for good. Issued invoices, bills and payroll records are kept as the law requires. This cannot be undone.') }}" data-prompt-field="reason" data-prompt-label="{{ __('Reason (kept in the audit log)') }}">
                                    @csrf
                                    <input type="hidden" name="reason" value="">
                                    <button class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-semibold text-red-600 hover:bg-red-50">{{ __('Anonymise') }}</button>
                                </form>
                            @endunless
                        </div>
                    </div>
                @empty
                    <p class="py-3 text-sm text-slate-400">{{ __('No match.') }}</p>
                @endforelse
            </div>
        @endif
        <p class="mt-4 text-xs text-slate-400">{{ __('Why anonymise instead of delete: tax law (ZATCA) requires invoices and accounting records to be kept for years. Anonymising removes the person from your live data while the numbers still add up. Invoices that were already issued keep the buyer details printed on them.') }}</p>
    </div>
</div>
@endsection
