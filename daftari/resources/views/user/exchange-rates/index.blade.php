@extends('layouts.app')

@section('title', __('Exchange Rates'))

@section('content')
@php($input = 'mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500')
<p class="text-sm text-slate-500 mb-6">{{ __('Store the rate for each foreign currency (1 unit = how many :base). Invoice and bill forms fill the latest stored rate when you pick that currency; you can still change it on the document.', ['base' => $company->currency]) }}</p>

@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

<form method="POST" action="{{ route('app.exchange-rates.auto') }}" class="bg-white rounded-xl border border-slate-100 p-6 mb-6 space-y-3">
    @csrf
    <input type="hidden" name="auto_exchange_rates" value="0">
    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="auto_exchange_rates" value="1" class="rounded border-slate-300" @checked($company->auto_exchange_rates)> {{ __('Fetch rates automatically every day') }}</label>
    <p class="text-xs text-slate-400">{{ __('Uses a public rate service. Only your base currency code is sent, nothing else. Automatic rates are indicative market rates; use manual entry when you need a bank or official rate.') }}</p>
    <button class="rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save') }}</button>
</form>

@if ($company->auto_exchange_rates)
<form method="POST" action="{{ route('app.exchange-rates.fetch') }}" class="mb-6">@csrf
    <button class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">{{ __('Fetch rates now') }}</button>
</form>
@endif

<form method="POST" action="{{ route('app.exchange-rates.store') }}" class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-4 gap-4 mb-6">
    @csrf
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Currency') }}</label>
        <select name="currency" required class="{{ $input }}">@foreach ($currencies as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></div>
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Rate (to :base)', ['base' => $company->currency]) }}</label><input type="number" step="0.000001" min="0.000001" name="rate" required value="{{ old('rate') }}" class="{{ $input }}"></div>
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Date') }}</label><input type="date" name="rate_date" required max="{{ now()->toDateString() }}" value="{{ old('rate_date', now()->toDateString()) }}" class="{{ $input }}"></div>
    <div class="flex items-end"><button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save rate') }}</button></div>
</form>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($rates->isEmpty())
        <p class="p-6 text-sm text-slate-500">{{ __('No exchange rates stored yet.') }}</p>
    @else
        <table class="min-w-full text-sm">
            <thead><tr class="text-start text-xs uppercase text-slate-400 border-b border-slate-100"><th class="px-4 py-3 text-start">{{ __('Date') }}</th><th class="px-4 py-3 text-start">{{ __('Currency') }}</th><th class="px-4 py-3 text-end">{{ __('Rate') }}</th><th class="px-4 py-3 text-start">{{ __('Source') }}</th><th></th></tr></thead>
            <tbody>
            @foreach ($rates as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-4 py-3">{{ $r->rate_date->format('Y-m-d') }}</td>
                    <td class="px-4 py-3 font-medium">{{ $r->currency }}</td>
                    <td class="px-4 py-3 text-end">{{ number_format((float) $r->rate, 6) }}</td>
                    <td class="px-4 py-3">{{ $r->source === 'auto' ? __('Automatic') : __('Manual') }}</td>
                    <td class="px-4 py-3 text-end">
                        <form method="POST" action="{{ route('app.exchange-rates.destroy', $r) }}" data-confirm="{{ __('Delete this rate?') }}">@csrf @method('DELETE')<button class="text-red-600 hover:underline text-xs">{{ __('Delete') }}</button></form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
