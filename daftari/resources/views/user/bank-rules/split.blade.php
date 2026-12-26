@extends('layouts.app')

@section('title', __('Split statement line'))

@section('content')
@php
    $total = number_format(abs((float) $line->amount), 2);
    $rows = old('splits', [['account_id' => '', 'amount' => '', 'memo' => ''], ['account_id' => '', 'amount' => '', 'memo' => '']]);
@endphp
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Split statement line') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ $line->date->format('Y-m-d') }} · {{ $line->description }} · <strong>{{ (float) $line->amount >= 0 ? '+' : '−' }}{{ $total }}</strong></p>
    <p class="text-sm text-slate-500">{{ __('Allocate the full amount across accounts (e.g. the fee, the VAT on it, an instalment). One journal is posted and the line is matched.') }}</p>
</div>
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif
<form method="POST" action="{{ route('app.bank-statement-lines.split.store', $line) }}" class="bg-white rounded-xl border border-slate-100 p-6 space-y-3">
    @csrf
    <div id="rows" class="space-y-3">
        @foreach ($rows as $i => $row)
            <div class="grid sm:grid-cols-12 gap-3 split-row">
                <select name="splits[{{ $i }}][account_id]" required class="sm:col-span-5 rounded-lg border border-slate-200" data-searchable>
                    <option value="">{{ __('Account') }}</option>
                    @foreach ($accounts as $a)<option value="{{ $a->id }}" @selected((string) ($row['account_id'] ?? '') === (string) $a->id)>{{ $a->code }} — {{ $a->name }}</option>@endforeach
                </select>
                <input type="number" step="0.01" min="0.01" name="splits[{{ $i }}][amount]" value="{{ $row['amount'] ?? '' }}" required placeholder="{{ __('Amount') }}" class="sm:col-span-3 rounded-lg border border-slate-200">
                <input name="splits[{{ $i }}][memo]" value="{{ $row['memo'] ?? '' }}" placeholder="{{ __('Memo') }}" class="sm:col-span-4 rounded-lg border border-slate-200">
            </div>
        @endforeach
    </div>
    <div class="flex items-center gap-3 pt-2">
        <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Post split') }}</button>
        <a href="{{ route('app.bank-reconciliations.show', $line->bank_reconciliation_id) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">{{ __('Back') }}</a>
    </div>
</form>
@endsection
