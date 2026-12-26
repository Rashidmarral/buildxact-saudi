@extends('layouts.app')

@section('title', isset($transfer) ? __('Edit transfer') : __('New transfer'))

@section('content')
<form method="POST" action="{{ isset($transfer) ? route('app.bank-transfers.update', $transfer) : route('app.bank-transfers.store') }}" class="max-w-xl space-y-6">
    @csrf
    @if (isset($transfer))
        @method('PUT')
    @endif

    <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-5">
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('From account') }}</label>
            <select name="from_bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('Select an account') }}</option>
                @foreach ($accounts as $account)
                    <option value="{{ $account->id }}" @selected(old('from_bank_account_id', $transfer->from_bank_account_id ?? $prefillFrom ?? null) == $account->id)>{{ $account->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('To account') }}</label>
            <select name="to_bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('Select an account') }}</option>
                @foreach ($accounts as $account)
                    <option value="{{ $account->id }}" @selected(old('to_bank_account_id', $transfer->to_bank_account_id ?? $prefillTo ?? null) == $account->id)>{{ $account->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="grid sm:grid-cols-2 gap-4">
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Amount (SAR)') }}</label>
                <input type="number" step="0.01" min="0.01" name="amount" value="{{ old('amount', $transfer->amount ?? '') }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Bank fee (optional)') }}</label>
                <input type="number" step="0.01" min="0" name="fee_amount" value="{{ old('fee_amount', ($transfer->fee_amount ?? 0) > 0 ? $transfer->fee_amount : '') }}" placeholder="0.00" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <p class="mt-1 text-xs text-slate-400">{{ __('The charge the bank takes for this transfer. It is booked as a bank charges expense and taken from the sending account on top of the amount.') }}</p>
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Date') }}</label>
                <input type="date" name="date" value="{{ old('date', isset($transfer) ? $transfer->date->toDateString() : now()->toDateString()) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            </div>
        </div>
        @if (app(\App\Services\Features\FeatureAccessService::class)->enabled(auth()->user()->company, 'project_cash_flow'))
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Project (optional)') }}</label>
                <select name="project_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($projects as $project)
                        <option value="{{ $project->id }}" @selected(old('project_id', $transfer->project_id ?? null) == $project->id)>{{ $project->name }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-slate-400">{{ __('Tags this transfer for the Project Cash Flow statement.') }}</p>
            </div>
        @endif
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Notes') }}</label>
            <textarea name="notes" rows="2" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $transfer->notes ?? '') }}</textarea>
        </div>
    </div>

    <div class="flex gap-3">
        <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2.5 font-semibold text-white hover:bg-brand-700">{{ isset($transfer) ? __('Update') : __('Save') }}</button>
        <a href="{{ isset($transfer) ? route('app.bank-transfers.show', $transfer) : route('app.bank-transfers.index') }}" class="rounded-lg border border-slate-200 px-6 py-2.5 font-semibold text-slate-600 hover:border-slate-300">{{ __('Cancel') }}</a>
    </div>
</form>
@endsection
