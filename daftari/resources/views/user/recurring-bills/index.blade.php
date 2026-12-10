@extends('layouts.app')

@section('title', __('Recurring Bills'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <p class="text-sm text-slate-500">{{ __('For rent, subscriptions and leases: a draft bill is created on each run date for you to check against the supplier\'s invoice and post.') }}</p>
    <a href="{{ route('app.recurring-bills.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New recurring bill') }}</a>
</div>
@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif
<div class="bg-white rounded-xl border border-slate-100">
    @if ($recurringBills->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No recurring bills yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-6 py-3 font-medium">{{ __('Title') }}</th><th class="px-6 py-3 font-medium">{{ __('Supplier') }}</th>
                <th class="px-6 py-3 font-medium">{{ __('Frequency') }}</th><th class="px-6 py-3 font-medium">{{ __('Next bill') }}</th>
                <th class="px-6 py-3 font-medium">{{ __('Created') }}</th><th class="px-6 py-3 font-medium">{{ __('Status') }}</th><th class="px-6 py-3"></th>
            </tr></thead>
            <tbody>
            @foreach ($recurringBills as $r)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-6 py-3 font-medium text-slate-800">{{ $r->title }}</td>
                    <td class="px-6 py-3">{{ $r->supplier->name }}</td>
                    <td class="px-6 py-3">{{ __(ucfirst($r->frequency)) }}</td>
                    <td class="px-6 py-3">{{ $r->status === 'active' ? $r->next_run_date->format('Y-m-d') : '—' }}</td>
                    <td class="px-6 py-3">{{ $r->generated_count }}</td>
                    <td class="px-6 py-3">{{ __(ucfirst($r->status)) }}</td>
                    <td class="px-6 py-3 text-end whitespace-nowrap">
                        @if ($r->status === 'active')
                            <form method="POST" action="{{ route('app.recurring-bills.pause', $r) }}" class="inline">@csrf<button class="text-xs font-semibold text-slate-600 hover:underline">{{ __('Pause') }}</button></form>
                        @elseif ($r->status === 'paused')
                            <form method="POST" action="{{ route('app.recurring-bills.resume', $r) }}" class="inline">@csrf<button class="text-xs font-semibold text-brand-700 hover:underline">{{ __('Resume') }}</button></form>
                        @endif
                        <form method="POST" action="{{ route('app.recurring-bills.destroy', $r) }}" class="inline ms-3" data-confirm="{{ __('Delete this recurring bill? Bills already created are unaffected.') }}">@csrf @method('DELETE')<button class="text-xs font-semibold text-red-600 hover:underline">{{ __('Delete') }}</button></form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
<div class="mt-4">@include('partials.pagination', ['paginator' => $recurringBills])</div>
@endsection
