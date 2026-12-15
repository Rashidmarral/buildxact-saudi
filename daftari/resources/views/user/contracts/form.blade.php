@extends('layouts.app')

@section('title', $contract->exists ? __('Edit contract') : __('New contract'))

@section('content')
<div class="max-w-3xl">
    <h1 class="mb-6 text-xl font-bold text-slate-900">{{ $contract->exists ? __('Edit contract') : __('New contract') }}</h1>
    <form method="POST" action="{{ $contract->exists ? route('app.contracts.update', $contract) : route('app.contracts.store') }}" x-data="{ kind: @js(old('kind', $contract->kind)) }" class="space-y-5 rounded-xl border border-slate-100 bg-white p-6">
        @csrf
        @if ($contract->exists) @method('PUT') @endif
        @if ($errors->any())<div class="rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Type') }}</label>
                <select name="kind" x-model="kind" class="w-full rounded-lg border border-slate-200 text-sm">
                    <option value="customer">{{ __('Customer contract') }}</option>
                    <option value="supplier">{{ __('Supplier contract') }}</option>
                    <option value="other">{{ __('Other (lease, partner…)') }}</option>
                </select>
            </div>
            <div x-show="kind === 'customer'">
                <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Client') }}</label>
                <select name="client_id" :disabled="kind !== 'customer'" class="w-full rounded-lg border border-slate-200 text-sm">
                    <option value="">{{ __('Select a client') }}</option>
                    @foreach ($clients as $c)<option value="{{ $c->id }}" @selected((string) old('client_id', $contract->client_id) === (string) $c->id)>{{ $c->display_name }}</option>@endforeach
                </select>
            </div>
            <div x-show="kind === 'supplier'" x-cloak>
                <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Supplier') }}</label>
                <select name="supplier_id" :disabled="kind !== 'supplier'" class="w-full rounded-lg border border-slate-200 text-sm">
                    <option value="">{{ __('Select a supplier') }}</option>
                    @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected((string) old('supplier_id', $contract->supplier_id) === (string) $s->id)>{{ $s->name }}</option>@endforeach
                </select>
            </div>
            <div x-show="kind === 'other'" x-cloak>
                <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Contract with') }}</label>
                <input type="text" name="counterparty_name" :disabled="kind !== 'other'" value="{{ old('counterparty_name', $contract->counterparty_name) }}" maxlength="255" class="w-full rounded-lg border border-slate-200 text-sm">
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div><label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Title') }}</label><input type="text" name="title" required maxlength="255" value="{{ old('title', $contract->title) }}" class="w-full rounded-lg border border-slate-200 text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Reference') }}</label><input type="text" name="reference" maxlength="100" value="{{ old('reference', $contract->reference) }}" class="w-full rounded-lg border border-slate-200 text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Start date') }}</label><input type="date" name="start_date" required value="{{ old('start_date', $contract->start_date?->format('Y-m-d')) }}" class="w-full rounded-lg border border-slate-200 text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-500 mb-1">{{ __('End date (leave empty if open-ended)') }}</label><input type="date" name="end_date" value="{{ old('end_date', $contract->end_date?->format('Y-m-d')) }}" class="w-full rounded-lg border border-slate-200 text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Contract value') }}</label><input type="number" step="0.01" min="0" name="value" value="{{ old('value', $contract->value) }}" class="w-full rounded-lg border border-slate-200 text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Remind me before it ends (days)') }}</label><input type="number" min="0" max="365" name="renewal_notice_days" required value="{{ old('renewal_notice_days', $contract->renewal_notice_days ?? 60) }}" class="w-full rounded-lg border border-slate-200 text-sm"></div>
        </div>

        <input type="hidden" name="auto_renews" value="0">
        <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="auto_renews" value="1" class="rounded border-slate-300" @checked(old('auto_renews', $contract->auto_renews))> {{ __('Renews automatically unless cancelled') }}</label>

        <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Status') }}</label>
            <select name="status" class="w-full rounded-lg border border-slate-200 text-sm sm:max-w-xs">
                <option value="active" @selected(old('status', $contract->status ?? 'active') === 'active')>{{ __('Active') }}</option>
                <option value="ended" @selected(old('status', $contract->status) === 'ended')>{{ __('Ended') }}</option>
            </select>
        </div>

        <div><label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Notes') }}</label><textarea name="notes" rows="3" maxlength="5000" class="w-full rounded-lg border border-slate-200 text-sm">{{ old('notes', $contract->notes) }}</textarea></div>

        <div class="flex gap-3">
            <button class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save contract') }}</button>
            <a href="{{ route('app.contracts.index') }}" class="rounded-lg border border-slate-200 px-5 py-2 text-sm font-semibold text-slate-600">{{ __('Cancel') }}</a>
        </div>
    </form>
</div>
@endsection
