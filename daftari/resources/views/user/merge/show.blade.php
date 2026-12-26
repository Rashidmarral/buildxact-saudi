@extends('layouts.app')

@section('title', __('Merge duplicates'))

@section('content')
<div class="max-w-3xl">
    <div class="mb-5">
        <h2 class="text-xl font-bold text-slate-900">{{ __('Merge duplicate :things', ['things' => __($def['label'])]) }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Pick the duplicate to remove and the record to keep. Every document, balance and history entry of the duplicate moves to the one you keep, then the duplicate is deleted. This cannot be undone.') }}</p>
    </div>

    @if ($errors->any())<div class="mb-4 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">{{ $errors->first() }}</div>@endif
    @if (session('merge_error'))<div class="mb-4 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">{{ session('merge_error') }}</div>@endif

    <form method="GET" class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-2 gap-5">
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Duplicate (will be removed)') }}</label>
            <select name="source" required class="mt-1 w-full rounded-lg border border-slate-200">
                <option value="">{{ __('Choose…') }}</option>
                @foreach ($records as $r)<option value="{{ $r->id }}" @selected($source == $r->id)>{{ $r->name }}</option>@endforeach
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Keep this one') }}</label>
            <select name="target" required class="mt-1 w-full rounded-lg border border-slate-200">
                <option value="">{{ __('Choose…') }}</option>
                @foreach ($records as $r)<option value="{{ $r->id }}" @selected($target == $r->id)>{{ $r->name }}</option>@endforeach
            </select>
        </div>
        <div class="sm:col-span-2"><button class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-700 hover:border-slate-300">{{ __('Preview merge') }}</button></div>
    </form>

    @if ($preview)
        <div class="mt-6 bg-white rounded-xl border border-slate-100 p-6">
            <h3 class="font-semibold text-slate-900">{{ $preview['source']->name }} &rarr; {{ $preview['target']->name }}</h3>

            @if ($preview['blockers'])
                <ul class="mt-3 list-disc ps-5 text-sm text-red-700 space-y-1">@foreach ($preview['blockers'] as $b)<li>{{ $b }}</li>@endforeach</ul>
            @else
                @if ($preview['counts'])
                    <p class="mt-3 text-sm text-slate-500">{{ __('These records will move to the one you keep:') }}</p>
                    <ul class="mt-2 text-sm text-slate-700 grid sm:grid-cols-2 gap-x-6">
                        @foreach ($preview['counts'] as $table => $n)<li class="flex justify-between border-b border-slate-50 py-1"><span>{{ ucfirst(str_replace('_', ' ', $table)) }}</span><span class="font-semibold">{{ $n }}</span></li>@endforeach
                    </ul>
                @else
                    <p class="mt-3 text-sm text-slate-500">{{ __('The duplicate has no linked records — it will simply be removed.') }}</p>
                @endif

                <form method="POST" action="{{ route('app.merge.store', $type) }}" class="mt-5 space-y-3" data-confirm="{{ __('Merge now? This cannot be undone.') }}">
                    @csrf
                    <input type="hidden" name="source" value="{{ $source }}"><input type="hidden" name="target" value="{{ $target }}">
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Reason') }}</label>
                        <input type="text" name="reason" required maxlength="255" value="{{ old('reason', __('Duplicate record')) }}" class="mt-1 w-full rounded-lg border border-slate-200">
                    </div>
                    <button type="submit" class="rounded-lg bg-red-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-red-700">{{ __('Merge and delete the duplicate') }}</button>
                </form>
            @endif
        </div>
    @endif
</div>
@endsection
