@extends('layouts.app')

@section('title', __('New Prepaid / Deferred Schedule'))

@section('content')
@php($input = 'mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('New prepaid / deferred schedule') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Record the original payment or invoice as usual (Dr Prepaid asset / Cr Cash, or Dr Cash / Cr Deferred revenue). This schedule then moves one equal share per month into the expense or revenue account.') }}</p>
</div>

@if ($errors->any())
    <div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"><ul class="list-disc ps-4">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif

<form method="POST" action="{{ route('app.amortization-schedules.store') }}" class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-2 gap-5">
    @csrf
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Type') }}</label>
        <select name="type" required class="{{ $input }}">
            <option value="prepaid_expense" @selected(old('type') === 'prepaid_expense')>{{ __('Prepaid expense (asset → expense)') }}</option>
            <option value="deferred_revenue" @selected(old('type') === 'deferred_revenue')>{{ __('Deferred revenue (liability → revenue)') }}</option>
        </select>
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Title') }}</label>
        <input type="text" name="title" required value="{{ old('title') }}" placeholder="{{ __('e.g. Annual insurance 2027') }}" class="{{ $input }}">
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Total amount') }}</label>
        <input type="number" step="0.01" min="0.01" name="total_amount" required value="{{ old('total_amount') }}" class="{{ $input }}">
    </div>
    <div class="grid grid-cols-2 gap-3">
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('First posting date') }}</label>
            <input type="date" name="start_date" required value="{{ old('start_date', now()->toDateString()) }}" class="{{ $input }}">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Months') }}</label>
            <input type="number" min="2" max="120" name="periods" required value="{{ old('periods', 12) }}" class="{{ $input }}">
        </div>
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Balance account (prepaid asset / deferred revenue liability)') }}</label>
        <select name="balance_account_id" required class="{{ $input }}" data-searchable>
            <option value="">—</option>
            @foreach ($accounts->whereIn('type', ['asset', 'liability']) as $account)
                <option value="{{ $account->id }}" @selected((string) old('balance_account_id') === (string) $account->id)>{{ $account->code }} — {{ $account->name }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('Expense / revenue account') }}</label>
        <select name="target_account_id" required class="{{ $input }}" data-searchable>
            <option value="">—</option>
            @foreach ($accounts->whereIn('type', ['expense', 'revenue']) as $account)
                <option value="{{ $account->id }}" @selected((string) old('target_account_id') === (string) $account->id)>{{ $account->code }} — {{ $account->name }}</option>
            @endforeach
        </select>
    </div>
    @if ($costCenters->isNotEmpty())
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Cost centre') }} <span class="text-slate-400">({{ __('optional') }})</span></label>
            <select name="cost_center_id" class="{{ $input }}">
                <option value="">—</option>
                @foreach ($costCenters as $cc)<option value="{{ $cc->id }}" @selected((string) old('cost_center_id') === (string) $cc->id)>{{ $cc->name }}</option>@endforeach
            </select>
        </div>
    @endif
    <div class="sm:col-span-2">
        <label class="block text-sm font-medium text-slate-700">{{ __('Notes') }} <span class="text-slate-400">({{ __('optional') }})</span></label>
        <textarea name="notes" rows="2" class="{{ $input }}">{{ old('notes') }}</textarea>
    </div>
    <div class="sm:col-span-2 flex gap-3">
        <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Create schedule') }}</button>
        <a href="{{ route('app.amortization-schedules.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600">{{ __('Back') }}</a>
    </div>
</form>
@endsection
