@extends('layouts.app')

@section('title', __('New offset'))

@section('content')
@php($input = 'mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500')
<div class="mb-4"><h1 class="text-xl font-bold text-slate-900">{{ __('New offset') }}</h1></div>

<form method="GET" class="max-w-3xl bg-white rounded-xl border border-slate-100 p-6 grid gap-4 sm:grid-cols-2">
    <div>
        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Customer') }}</label>
        <select name="client_id" onchange="this.form.submit()" class="{{ $input }}" data-search>
            <option value="">{{ __('Select a customer') }}</option>
            @foreach ($clients as $c)<option value="{{ $c->id }}" @selected($client?->id === $c->id)>{{ $c->name }}</option>@endforeach
        </select>
    </div>
    <div>
        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Supplier') }}</label>
        <select name="supplier_id" onchange="this.form.submit()" class="{{ $input }}" data-search>
            <option value="">{{ __('Select a supplier') }}</option>
            @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected($supplier?->id === $s->id)>{{ $s->name }}</option>@endforeach
        </select>
    </div>
</form>

@if ($client && $supplier)
    <div class="mt-4 max-w-3xl grid gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-slate-100 bg-white p-4"><p class="text-xs text-slate-500">{{ __('Customer owes you') }}</p><p class="mt-1 text-lg font-bold text-slate-900">{{ \App\Support\Money::format($receivable) }}</p></div>
        <div class="rounded-xl border border-slate-100 bg-white p-4"><p class="text-xs text-slate-500">{{ __('You owe the supplier') }}</p><p class="mt-1 text-lg font-bold text-slate-900">{{ \App\Support\Money::format($payable) }}</p></div>
        <div class="rounded-xl border border-slate-100 bg-white p-4"><p class="text-xs text-slate-500">{{ __('Most you can offset') }}</p><p class="mt-1 text-lg font-bold text-brand-700">{{ \App\Support\Money::format($max) }}</p></div>
    </div>

    @if ($max > 0)
        <form method="POST" action="{{ route('app.contra-settlements.store') }}" class="mt-4 max-w-3xl bg-white rounded-xl border border-slate-100 p-6 grid gap-4 sm:grid-cols-2" data-confirm="{{ __('Offset these balances? Both sides will be marked paid by the amount, oldest documents first.') }}">
            @csrf
            <input type="hidden" name="client_id" value="{{ $client->id }}">
            <input type="hidden" name="supplier_id" value="{{ $supplier->id }}">
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Amount to offset') }}</label>
                <input type="number" name="amount" step="0.01" min="0.01" max="{{ $max }}" value="{{ old('amount', $max) }}" required class="{{ $input }}">
            </div>
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Date') }}</label>
                <input type="date" name="date" value="{{ old('date', now()->toDateString()) }}" required class="{{ $input }}">
            </div>
            <div class="sm:col-span-2">
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Notes') }}</label>
                <input type="text" name="notes" maxlength="1000" value="{{ old('notes') }}" class="{{ $input }}">
            </div>
            @if ($errors->any())<p class="sm:col-span-2 text-sm text-red-600">{{ $errors->first() }}</p>@endif
            <div class="sm:col-span-2 flex items-center gap-3">
                <button type="submit" class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Offset balances') }}</button>
                <a href="{{ route('app.contra-settlements.index') }}" class="text-sm text-slate-500">{{ __('Cancel') }}</a>
            </div>
            <p class="sm:col-span-2 text-xs text-slate-500">{{ __('Applied to the oldest open invoices and bills first. Only documents in your base currency, and invoices without retention, are offset.') }}</p>
        </form>
    @else
        <p class="mt-4 max-w-3xl text-sm text-slate-500">{{ __('There is nothing to offset — one of the two sides has no open balance in your base currency.') }}</p>
    @endif
@endif
@endsection
