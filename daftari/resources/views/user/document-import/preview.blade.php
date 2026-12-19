@extends('layouts.app')

@section('title', __('Import preview'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Import preview') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Nothing has been saved yet. Check the list below, then confirm.') }}</p>
</div>

@if (count($problems))
    <div class="mb-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
        <p class="font-semibold mb-1">{{ __(':n row(s) or document(s) will be skipped:', ['n' => count($problems)]) }}</p>
        <ul class="list-disc ps-5">@foreach ($problems as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif

<div class="mb-4 grid gap-4 sm:grid-cols-2">
    <div class="rounded-xl border border-slate-100 bg-white p-4"><div class="text-xs text-slate-500">{{ __('Will be imported') }}</div><div class="mt-1 text-xl font-bold text-emerald-700">{{ count($docs) }}</div></div>
    <div class="rounded-xl border border-slate-100 bg-white p-4"><div class="text-xs text-slate-500">{{ __('Total value') }}</div><div class="mt-1 text-xl font-bold text-slate-900">{{ number_format(collect($docs)->sum('total'), 2) }}</div></div>
</div>

<div class="mb-4 overflow-x-auto rounded-xl border border-slate-100 bg-white">
    <table class="w-full text-sm">
        <thead><tr class="text-slate-500 border-b border-slate-100 bg-slate-50/60">
            <th class="py-3 px-4 text-start font-medium">{{ $type === 'payments' ? __('Invoice · date') : __('Number') }}</th>
            <th class="py-3 px-4 text-start font-medium">{{ __('Party') }}</th>
            <th class="py-3 px-4 text-start font-medium">{{ __('Date') }}</th>
            <th class="py-3 px-4 text-end font-medium">{{ __('Lines') }}</th>
            <th class="py-3 px-4 text-end font-medium">{{ __('Total incl. VAT') }}</th>
        </tr></thead>
        <tbody>
        @forelse ($docs as $d)
            <tr class="border-b border-slate-50"><td class="py-2 px-4 font-medium">{{ $d['key'] }}</td><td class="py-2 px-4">{{ $d['label'] }}</td><td class="py-2 px-4">{{ $d['date'] }}</td><td class="py-2 px-4 text-end">{{ $d['lines'] }}</td><td class="py-2 px-4 text-end tabular-nums">{{ number_format($d['total'], 2) }}</td></tr>
        @empty
            <tr><td colspan="5" class="py-10 text-center text-slate-400">{{ __('Nothing in this file can be imported.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<div class="flex gap-3">
    @if (count($docs))
        <form method="POST" action="{{ route('app.document-import.commit') }}" data-confirm="{{ __('Post these documents to your books now?') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Confirm import') }}</button>
        </form>
    @endif
    <a href="{{ route('app.document-import.show', ['type' => $type]) }}" class="rounded-lg border border-slate-200 bg-white px-5 py-2 text-sm font-semibold text-slate-600">{{ __('Back') }}</a>
</div>
@endsection
