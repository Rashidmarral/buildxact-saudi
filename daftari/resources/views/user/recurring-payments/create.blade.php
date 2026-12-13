@extends('layouts.app')

@section('title', __('New Recurring Payment'))

@section('content')
@php $input = 'mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 text-sm'; @endphp
<div class="mb-6"><h1 class="text-2xl font-bold text-slate-900">{{ __('New recurring payment') }}</h1></div>
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"><ul class="list-disc ps-4">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
<form method="POST" action="{{ route('app.recurring-payments.store') }}" class="space-y-6">
    @csrf
    <div class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-3 gap-5">
        <div class="sm:col-span-2"><label class="block text-sm font-medium text-slate-700">{{ __('Title') }}</label><input name="title" required value="{{ old('title') }}" placeholder="{{ __('e.g. Office rent') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Pay from') }}</label>
            <select name="bank_account_id" required class="{{ $input }}"><option value="">—</option>@foreach ($bankAccounts as $b)<option value="{{ $b->id }}" @selected((string) old('bank_account_id') === (string) $b->id)>{{ $b->name }}</option>@endforeach</select></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Supplier') }} <span class="text-slate-400">({{ __('optional') }})</span></label>
            <select name="supplier_id" class="{{ $input }}" data-searchable><option value="">—</option>@foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected((string) old('supplier_id') === (string) $s->id)>{{ $s->name }}</option>@endforeach</select></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Payee name') }} <span class="text-slate-400">({{ __('if no supplier') }})</span></label><input name="payee_name" value="{{ old('payee_name') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Charge to account') }}</label>
            <select name="counter_account_id" class="{{ $input }}" data-searchable><option value="">{{ __('Default (Operating expenses, or supplier payable)') }}</option>@foreach ($accounts as $a)<option value="{{ $a->id }}" @selected((string) old('counter_account_id') === (string) $a->id)>{{ $a->code }} — {{ $a->name }}</option>@endforeach</select></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Amount') }}</label><input type="number" step="0.01" min="0.01" name="amount" required value="{{ old('amount') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Method') }}</label>
            <select name="method" class="{{ $input }}">@foreach (['bank_transfer' => __('Bank transfer'), 'cash' => __('Cash'), 'card' => __('Card')] as $v => $l)<option value="{{ $v }}" @selected(old('method', 'bank_transfer') === $v)>{{ $l }}</option>@endforeach</select></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Reference') }}</label><input name="reference" value="{{ old('reference') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Frequency') }}</label>
            <select name="frequency" class="{{ $input }}">@foreach (['weekly' => __('Weekly'), 'monthly' => __('Monthly'), 'quarterly' => __('Quarterly'), 'yearly' => __('Yearly')] as $v => $l)<option value="{{ $v }}" @selected(old('frequency', 'monthly') === $v)>{{ $l }}</option>@endforeach</select></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('First payment date') }}</label><input type="date" name="start_date" required value="{{ old('start_date', now()->toDateString()) }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('End date') }} <span class="text-slate-400">({{ __('optional') }})</span></label><input type="date" name="end_date" value="{{ old('end_date') }}" class="{{ $input }}"></div>
        <div class="sm:col-span-3"><label class="block text-sm font-medium text-slate-700">{{ __('Notes') }}</label><input name="notes" value="{{ old('notes') }}" class="{{ $input }}"></div>
    </div>
    <div class="flex gap-3">
        <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save') }}</button>
        <a href="{{ route('app.recurring-payments.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600">{{ __('Back') }}</a>
    </div>
</form>
@endsection
