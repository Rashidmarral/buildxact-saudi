@extends('layouts.app')

@section('title', __('Sell a gift card'))

@section('content')
<div class="mb-6"><h1 class="text-2xl font-bold text-slate-900">{{ __('Sell a gift card') }}</h1>
<p class="text-sm text-slate-500 mt-1 max-w-2xl">{{ __('The money received is held as a liability until the card is spent at the till. VAT is charged on the goods when the card is used, not now.') }}</p></div>

@if ($errors->any())
    <div class="mb-4 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">@foreach ($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>
@endif

<form method="POST" action="{{ route('app.gift-cards.store') }}" class="max-w-xl space-y-4 bg-white rounded-xl border border-slate-100 p-6">
    @csrf
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Amount') }}</label>
        <input type="number" step="0.01" min="1" name="amount" required value="{{ old('amount') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Money received into') }}</label>
        <select name="bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            @foreach ($accounts as $account)
                <option value="{{ $account->id }}" @selected((string) old('bank_account_id') === (string) $account->id)>{{ $account->name }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Card code (optional)') }}</label>
        <input type="text" name="code" maxlength="40" value="{{ old('code') }}" placeholder="{{ __('Leave empty to generate one') }}" class="mt-1 w-full rounded-lg border border-slate-200 uppercase focus:border-brand-500 focus:ring-brand-500">
    </div>
    <div class="grid sm:grid-cols-2 gap-4">
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Expires on (optional)') }}</label>
            <input type="date" name="expires_at" value="{{ old('expires_at') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Holder name (optional)') }}</label>
            <input type="text" name="holder_name" maxlength="150" value="{{ old('holder_name') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Notes (optional)') }}</label>
        <input type="text" name="notes" maxlength="255" value="{{ old('notes') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
    </div>
    <button class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Sell gift card') }}</button>
</form>
@endsection
