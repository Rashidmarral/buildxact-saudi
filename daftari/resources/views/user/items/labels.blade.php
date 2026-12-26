@extends('layouts.app')

@section('title', __('Barcode labels'))

@section('content')
<style>
    .label-grid { display: grid; gap: 6px; grid-template-columns: repeat({{ $settings['columns'] }}, minmax(0, 1fr)); }
    .label-cell { border: 1px dashed #cbd5e1; border-radius: 4px; padding: 6px 8px; text-align: center; break-inside: avoid; background: #fff; }
    .label-cell .nm { font-size: 11px; font-weight: 600; line-height: 1.2; max-height: 2.4em; overflow: hidden; }
    .label-cell .cd { font-size: 10px; letter-spacing: .08em; margin-top: 2px; font-family: ui-monospace, monospace; }
    .label-cell .pr { font-size: 12px; font-weight: 700; margin-top: 2px; }
    @media print {
        body * { visibility: hidden; }
        #label-sheet, #label-sheet * { visibility: visible; }
        #label-sheet { position: absolute; inset: 0; width: 100%; }
        .label-cell { border-color: transparent; }
    }
</style>

<div class="mb-4 flex flex-wrap items-start justify-between gap-3 print:hidden">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Barcode labels') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __(':n label(s) ready to print. Use your browser\'s print dialog and set margins to "None" for best alignment on label sheets.', ['n' => $labels->count() * $settings['copies']]) }}</p>
    </div>
    <div class="flex gap-2">
        <a href="{{ route('app.items.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back to items') }}</a>
        <button type="button" onclick="window.print()" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Print') }}</button>
    </div>
</div>

<form method="POST" action="{{ route('app.items.labels') }}" class="mb-4 flex flex-wrap items-end gap-4 rounded-xl border border-slate-100 bg-white p-4 print:hidden">
    @csrf
    @foreach ($ids as $id)<input type="hidden" name="ids[]" value="{{ $id }}">@endforeach
    <label class="text-xs text-slate-500">{{ __('Copies of each') }}
        <input type="number" name="copies" min="1" max="100" value="{{ $settings['copies'] }}" class="mt-1 block w-24 rounded-lg border border-slate-200 text-sm">
    </label>
    <label class="text-xs text-slate-500">{{ __('Labels per row') }}
        <select name="columns" class="mt-1 block w-24 rounded-lg border border-slate-200 text-sm">
            @foreach (range(1, 6) as $c)<option value="{{ $c }}" @selected($settings['columns'] === $c)>{{ $c }}</option>@endforeach
        </select>
    </label>
    <label class="flex items-center gap-2 text-sm text-slate-600"><input type="hidden" name="show_name" value="0"><input type="checkbox" name="show_name" value="1" @checked($settings['show_name'])> {{ __('Show name') }}</label>
    <label class="flex items-center gap-2 text-sm text-slate-600"><input type="hidden" name="show_price" value="0"><input type="checkbox" name="show_price" value="1" @checked($settings['show_price'])> {{ __('Show price') }}</label>
    <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Update') }}</button>
</form>

@if ($skipped->isNotEmpty())
    <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 print:hidden">
        {{ __('Skipped (no barcode or SKU, or it contains characters a barcode can\'t hold):') }}
        {{ $skipped->pluck('name')->implode(', ') }}
    </div>
@endif

@if ($labels->isEmpty())
    <p class="rounded-xl border border-slate-100 bg-white px-6 py-10 text-center text-sm text-slate-500">{{ __('None of the selected items has a barcode or SKU to print.') }}</p>
@else
    <div id="label-sheet" class="label-grid" dir="ltr">
        @foreach ($labels as $l)
            @for ($i = 0; $i < $settings['copies']; $i++)
                <div class="label-cell">
                    @if ($settings['show_name'])<div class="nm">{{ $l['item']->name }}</div>@endif
                    {!! \App\Support\Code128Svg::svg($l['code'], 44) !!}
                    <div class="cd">{{ $l['code'] }}</div>
                    @if ($settings['show_price'])<div class="pr">{{ \App\Support\Money::format($l['item']->unit_price) }}</div>@endif
                </div>
            @endfor
        @endforeach
    </div>
@endif
@endsection
