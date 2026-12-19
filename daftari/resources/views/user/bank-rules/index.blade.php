@extends('layouts.app')

@section('title', __('Bank Rules'))

@section('content')
@php($input = 'mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500')
<p class="text-sm text-slate-500 mb-6">{{ __('Teach the system how to book bank movements that have no document — fees, interest, subscriptions. When a statement line\'s description contains the text, it is posted to the chosen account and matched automatically. Rules do not add VAT; use an expense for taxable items.') }}</p>

@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

<form method="POST" action="{{ route('app.bank-rules.store') }}" class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-3 gap-4 mb-6">
    @csrf
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Rule name') }}</label><input name="name" required value="{{ old('name') }}" placeholder="{{ __('Bank charges') }}" class="{{ $input }}"></div>
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Description contains') }}</label><input name="contains" required value="{{ old('contains') }}" placeholder="{{ __('SERVICE FEE') }}" class="{{ $input }}"></div>
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Direction') }}</label>
        <select name="direction" class="{{ $input }}"><option value="any">{{ __('Money in or out') }}</option><option value="out">{{ __('Money out only') }}</option><option value="in">{{ __('Money in only') }}</option></select></div>
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Post to account') }}</label>
        <select name="account_id" required class="{{ $input }}" data-searchable><option value="">—</option>
            @foreach ($accounts as $a)<option value="{{ $a->id }}" @selected((string) old('account_id') === (string) $a->id)>{{ $a->code }} — {{ $a->name }}</option>@endforeach</select></div>
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Bank account') }}</label>
        <select name="bank_account_id" class="{{ $input }}"><option value="">{{ __('All bank accounts') }}</option>
            @foreach ($bankAccounts as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select></div>
    <div><label class="block text-sm font-medium text-slate-700">{{ __('Memo') }} <span class="text-slate-400">({{ __('optional') }})</span></label><input name="memo" value="{{ old('memo') }}" class="{{ $input }}"></div>
    <label class="sm:col-span-3 flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="auto_apply" value="1" class="rounded border-slate-300"> {{ __('Apply automatically when a statement is imported (otherwise use "Apply bank rules" on the reconciliation)') }}</label>
    <div class="sm:col-span-3"><button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Add rule') }}</button></div>
</form>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($rules->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No bank rules yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-6 py-3 font-medium">{{ __('Rule') }}</th><th class="px-6 py-3 font-medium">{{ __('Contains') }}</th>
                <th class="px-6 py-3 font-medium">{{ __('Posts to') }}</th><th class="px-6 py-3 font-medium">{{ __('Used') }}</th><th class="px-6 py-3"></th>
            </tr></thead>
            <tbody>
            @foreach ($rules as $rule)
                <tr class="border-b border-slate-50 last:border-0 {{ $rule->is_active ? '' : 'opacity-50' }}">
                    <td class="px-6 py-3 font-medium text-slate-800">{{ $rule->name }}<span class="block text-xs font-normal text-slate-400">{{ $rule->bankAccount?->name ?? __('All bank accounts') }} · {{ $rule->direction }}{{ $rule->auto_apply ? ' · '.__('auto') : '' }}</span></td>
                    <td class="px-6 py-3">{{ $rule->contains }}</td>
                    <td class="px-6 py-3">{{ $rule->account->code }} {{ $rule->account->name }}</td>
                    <td class="px-6 py-3">{{ $rule->applied_count }}</td>
                    <td class="px-6 py-3 text-end whitespace-nowrap">
                        <form method="POST" action="{{ route('app.bank-rules.toggle', $rule) }}" class="inline">@csrf<button class="text-xs font-semibold text-slate-600 hover:underline">{{ $rule->is_active ? __('Disable') : __('Enable') }}</button></form>
                        <form method="POST" action="{{ route('app.bank-rules.destroy', $rule) }}" class="inline ms-3" data-confirm="{{ __('Delete this bank rule? Lines it already posted are not affected.') }}">@csrf @method('DELETE')<button class="text-xs font-semibold text-red-600 hover:underline">{{ __('Delete') }}</button></form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
