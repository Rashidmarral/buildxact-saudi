@extends('layouts.app')

@section('title', $title)

@section('content')
@php
    $input = 'mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 text-sm';
    $r = fn ($k) => old($k, $rule[$k] ?? '');
    $labels = ['payment_terms_days' => __('Payment terms (days)'), 'credit_limit' => __('Credit limit'), 'add_tag' => __('Tags')];
@endphp
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ $title }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __(':n selected record(s). Leave a field blank to keep each record\'s current value. You see the old and new values before anything is saved.', ['n' => count($ids)]) }}</p>
</div>
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

<form method="POST" action="{{ route($postRoute) }}" class="bg-white rounded-xl border border-slate-100 p-6 mb-6">
    @csrf
    <input type="hidden" name="stage" value="preview">
    @foreach ($ids as $id)<input type="hidden" name="ids[]" value="{{ $id }}">@endforeach
    <div class="grid sm:grid-cols-2 gap-5 max-w-2xl">
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Payment terms (days)') }}</label>
            <input type="number" min="0" max="365" step="1" name="payment_terms_days" value="{{ $r('payment_terms_days') }}" class="{{ $input }}"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Credit limit') }}</label>
            <input type="number" min="0" step="0.01" name="credit_limit" value="{{ $r('credit_limit') }}" class="{{ $input }}"></div>
        <div class="sm:col-span-2"><label class="block text-sm font-medium text-slate-700">{{ __('Add a tag') }}</label>
            <input type="text" maxlength="40" name="add_tag" value="{{ $r('add_tag') }}" class="{{ $input }}" placeholder="{{ __('e.g. VIP, Government') }}">
            <p class="mt-1 text-xs text-slate-400">{{ __('Added to the tags each record already has. Nothing is removed.') }}</p></div>
    </div>
    <div class="mt-4 flex gap-3">
        <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Preview changes') }}</button>
        <a href="{{ route($indexRoute) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600">{{ __('Cancel') }}</a>
    </div>
</form>

@if ($rows)
    @php $changing = $rows->where('skip', false)->count(); @endphp
    <div class="bg-white rounded-xl border border-slate-100 mb-4">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-6 py-3 font-medium">{{ __('Name') }}</th>
                @foreach ($rule as $field => $v)<th class="px-6 py-3 font-medium">{{ $labels[$field] }}</th>@endforeach
                <th class="px-6 py-3 font-medium">{{ __('Note') }}</th>
            </tr></thead>
            <tbody>
            @foreach ($rows as $row)
                <tr class="border-b border-slate-50 last:border-0 {{ $row['skip'] ? 'text-slate-400' : '' }}">
                    <td class="px-6 py-3">{{ $row['record']->{$nameField} }}</td>
                    @foreach ($row['changes'] as $field => $c)
                        <td class="px-6 py-3">{{ $c['old'] === null ? '—' : $c['old'] }} → <span class="font-semibold {{ $row['skip'] ? '' : 'text-slate-900' }}">{{ $c['new'] }}</span></td>
                    @endforeach
                    <td class="px-6 py-3 text-xs">{{ $row['skip'] ? __('Unchanged') : '' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @if ($changing > 0)
        <form method="POST" action="{{ route($postRoute) }}" data-confirm="{{ __('Apply these changes to :n record(s)?', ['n' => $changing]) }}">
            @csrf
            <input type="hidden" name="stage" value="apply">
            @foreach ($ids as $id)<input type="hidden" name="ids[]" value="{{ $id }}">@endforeach
            @foreach ($rule as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Apply to :n record(s)', ['n' => $changing]) }}</button>
        </form>
    @else
        <p class="text-sm text-slate-500">{{ __('Nothing would change with these values.') }}</p>
    @endif
@endif
@endsection
