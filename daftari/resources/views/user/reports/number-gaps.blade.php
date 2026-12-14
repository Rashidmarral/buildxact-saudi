@extends('layouts.app')

@section('title', __('Document number gaps'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-semibold text-slate-900">{{ __('Document number gaps') }}</h1>
    <p class="mt-1 text-sm text-slate-500">{{ __('Checks each numbering series for numbers that were handed out but no longer exist. Cancelled and voided documents keep their number, so they are not gaps. Auditors and ZATCA reviewers ask about missing numbers in a sequence.') }}</p>
</div>

<div class="mb-5 flex flex-wrap gap-2">
    @foreach ($labels as $key => $label)
        <a href="{{ route('app.reports.number-gaps', ['type' => $key]) }}"
           class="inline-flex items-center gap-2 rounded-full border px-3 py-1.5 text-sm font-medium {{ $type === $key ? 'border-brand-600 bg-brand-50 text-brand-700' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50' }}">
            {{ $label }}
            <span class="rounded-full px-2 text-xs {{ ($summary[$key] ?? 0) > 0 ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-700' }}">{{ $summary[$key] ?? 0 }}</span>
        </a>
    @endforeach
</div>

@forelse ($series as $s)
    <div class="mb-4 rounded-2xl border border-slate-200 bg-white p-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <div class="text-sm font-semibold text-slate-900">{{ __('Series') }}: {{ $s['series'] }}</div>
                <div class="text-xs text-slate-500">{{ $s['from'] }} → {{ $s['to'] }} · {{ trans_choice(':n document|:n documents', $s['count'], ['n' => $s['count']]) }}</div>
            </div>
            @if (! $s['missing'] && ! $s['deleted'])
                <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-700">{{ __('No gaps') }}</span>
            @endif
        </div>

        @if ($s['missing'])
            <div class="mt-3">
                <div class="text-xs font-semibold uppercase text-amber-700">{{ __('Missing numbers') }} ({{ count($s['missing']) }})</div>
                <div class="mt-1 flex flex-wrap gap-1.5">
                    @foreach ($s['missing'] as $n)
                        <span class="rounded-md bg-amber-50 px-2 py-0.5 font-mono text-xs text-amber-800">{{ $n }}</span>
                    @endforeach
                </div>
            </div>
        @endif

        @if ($s['deleted'])
            <div class="mt-3">
                <div class="text-xs font-semibold uppercase text-slate-600">{{ __('Deleted (still in the recycle bin)') }} ({{ count($s['deleted']) }})</div>
                <div class="mt-1 flex flex-wrap gap-1.5">
                    @foreach ($s['deleted'] as $n)
                        <span class="rounded-md bg-slate-100 px-2 py-0.5 font-mono text-xs text-slate-700">{{ $n }}</span>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
@empty
    <div class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center text-sm text-slate-500">{{ __('No documents of this type yet.') }}</div>
@endforelse
@endsection
