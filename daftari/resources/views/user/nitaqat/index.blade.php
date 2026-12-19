@extends('layouts.app')

@section('title', __('Saudization (Nitaqat)'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Saudization (Nitaqat)') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Headcount of active employees by nationality. Band cut-offs come from your own Nitaqat certificate — enter them below.') }}</p>
</div>

@if (session('status'))<div class="mb-4 rounded-xl border border-emerald-100 bg-emerald-50 p-4 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">{{ $errors->first() }}</div>@endif

<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="bg-white rounded-xl border border-slate-100 p-5"><div class="text-xs text-slate-400">{{ __('Active employees') }}</div><div class="text-2xl font-bold text-slate-900 mt-1">{{ $total }}</div></div>
    <div class="bg-white rounded-xl border border-slate-100 p-5"><div class="text-xs text-slate-400">{{ __('Saudi') }}</div><div class="text-2xl font-bold text-emerald-600 mt-1">{{ $saudi }}</div></div>
    <div class="bg-white rounded-xl border border-slate-100 p-5"><div class="text-xs text-slate-400">{{ __('Non-Saudi') }}</div><div class="text-2xl font-bold text-slate-900 mt-1">{{ $nonSaudi }}</div></div>
    <div class="bg-white rounded-xl border border-slate-100 p-5">
        <div class="text-xs text-slate-400">{{ __('Saudization %') }}</div>
        <div class="text-2xl font-bold text-slate-900 mt-1">{{ number_format($percent, 2) }}%</div>
        <div class="text-xs mt-1 {{ $band === 'red' ? 'text-red-600 font-semibold' : 'text-slate-500' }}">
            @if ($band === null) {{ __('Enter thresholds to see your band') }}
            @elseif ($band === 'red') {{ __('Red — below the lowest band') }}
            @else {{ __($bands[$band]) }} @endif
        </div>
    </div>
</div>

@if ($next && $next['needed'] > 0)
    <div class="mb-6 rounded-xl border border-amber-100 bg-amber-50 p-4 text-sm text-amber-800">
        {{ __('To reach :band (:target%) you need :n more Saudi employee(s), assuming no other changes.', ['band' => __($bands[$next['band']]), 'target' => rtrim(rtrim(number_format($next['target'], 2), '0'), '.'), 'n' => $next['needed']]) }}
    </div>
@endif

<form method="POST" action="{{ route('app.nitaqat.update') }}" class="bg-white rounded-xl border border-slate-100 p-5 mb-6">
    @csrf @method('PUT')
    <h2 class="font-semibold text-slate-900 mb-1">{{ __('Band thresholds (minimum Saudi %)') }}</h2>
    <p class="text-xs text-slate-400 mb-4">{{ __('Below the Low green figure counts as Red. Leave a band empty to skip it.') }}</p>
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        @foreach ($bands as $key => $label)
            <label class="text-sm text-slate-600">{{ __($label) }}
                <input type="number" step="0.01" min="0" max="100" name="thresholds[{{ $key }}]" value="{{ old('thresholds.'.$key, $thresholds[$key] ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200">
            </label>
        @endforeach
    </div>
    <div class="mt-4 text-end"><button type="submit" class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save thresholds') }}</button></div>
</form>

<div class="bg-white rounded-xl border border-slate-100 overflow-hidden">
    <table class="w-full text-sm">
        <thead><tr class="text-slate-500 border-b border-slate-100 bg-slate-50/60"><th class="py-3 px-5 text-start font-medium">{{ __('Employee') }}</th><th class="py-3 px-5 text-start font-medium">{{ __('Nationality') }}</th><th class="py-3 px-5 text-start font-medium">{{ __('Counted as') }}</th></tr></thead>
        <tbody>
            @foreach ($employees as $e)
                <tr class="border-b border-slate-50 last:border-0"><td class="py-3 px-5">{{ $e->full_name }}</td><td class="py-3 px-5">{{ $e->nationality ?: '—' }}</td><td class="py-3 px-5">{{ $e->is_saudi ? __('Saudi') : __('Non-Saudi') }}</td></tr>
            @endforeach
        </tbody>
    </table>
</div>
<p class="mt-3 text-xs text-slate-400">{{ __('Each active employee counts as one head. Official Nitaqat weighting (part-time, low-salary, disabled employees and so on) is not applied, so treat this as an estimate and confirm in the Qiwa portal.') }}</p>
@endsection
