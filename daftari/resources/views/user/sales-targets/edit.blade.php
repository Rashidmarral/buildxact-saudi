@extends('layouts.app')

@section('title', __('Set sales targets'))

@section('content')
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <form method="GET" class="flex items-end gap-3">
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Year') }}</label>
            <input type="number" name="year" min="2000" max="2100" value="{{ $year }}" class="mt-1 w-24 rounded-lg border border-slate-200 text-sm">
        </div>
        <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Load') }}</button>
    </form>
    <a href="{{ route('app.salespersons.targets', ['year' => $year]) }}" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('Back to achievement') }}</a>
</div>

<p class="mb-3 text-xs text-slate-500">{{ __('Enter each salesperson\'s monthly net sales target (before VAT). Leave a month empty or 0 for no target.') }}</p>

@if ($people->isEmpty())
    <p class="rounded-xl border border-slate-100 bg-white px-6 py-8 text-sm text-slate-500">{{ __('Add a salesperson first.') }}</p>
@else
<form method="POST" action="{{ route('app.salespersons.targets.save') }}" class="rounded-xl border border-slate-100 bg-white">
    @csrf
    <input type="hidden" name="year" value="{{ $year }}">
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-3 py-3 text-start font-medium">{{ __('Salesperson') }}</th>
                @foreach (range(1, 12) as $m)<th class="px-1 py-3 text-center font-medium">{{ \Illuminate\Support\Carbon::create(2000, $m, 1)->translatedFormat('M') }}</th>@endforeach
            </tr></thead>
            <tbody>
            @foreach ($people as $p)
                <tr class="border-b border-slate-50">
                    <td class="whitespace-nowrap px-3 py-2">{{ $p->name }}</td>
                    @foreach (range(1, 12) as $m)
                        <td class="px-1 py-2"><input type="number" step="0.01" min="0" name="targets[{{ $p->id }}][{{ $m }}]" value="{{ old('targets.'.$p->id.'.'.$m, isset($targets[$p->id][$m]) ? rtrim(rtrim(number_format((float) $targets[$p->id][$m], 2, '.', ''), '0'), '.') : '') }}" class="w-24 rounded-lg border border-slate-200 text-end text-xs tabular-nums"></td>
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="border-t border-slate-100 p-4"><button class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save targets') }}</button></div>
</form>
@endif
@endsection
