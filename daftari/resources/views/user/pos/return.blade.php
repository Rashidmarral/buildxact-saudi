@extends('layouts.app')

@section('title', __('Return items'))

@section('content')
<div class="flex items-center justify-between mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('Return items') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Sale :number', ['number' => $sale->sale_number]) }}</p>
    </div>
    <a href="{{ route('app.pos.sales.show', $sale) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back to receipt') }}</a>
</div>

@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

@unless ($openShift)
    <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">{{ __('No shift is open on register :name. Open a shift first — the refund is paid from its till.', ['name' => $sale->register->name ?? '—']) }}</div>
@endunless

<form method="POST" action="{{ route('app.pos.returns.store', $sale) }}" class="bg-white rounded-xl border border-slate-100 p-6 space-y-5">
    @csrf
    <table class="min-w-full text-sm">
        <thead><tr class="text-xs uppercase text-slate-400 border-b border-slate-100">
            <th class="py-2 text-start">{{ __('Item') }}</th><th class="py-2 text-end">{{ __('Sold') }}</th><th class="py-2 text-end">{{ __('Already returned') }}</th><th class="py-2 text-end">{{ __('Return now') }}</th>
        </tr></thead>
        <tbody>
        @foreach ($sale->items as $line)
            @php($left = $remaining[$line->id])
            <tr class="border-b border-slate-50">
                <td class="py-2">{{ $line->description }}</td>
                <td class="py-2 text-end tabular-nums">{{ rtrim(rtrim(number_format((float) $line->quantity, 3, '.', ''), '0'), '.') }}</td>
                <td class="py-2 text-end tabular-nums">{{ rtrim(rtrim(number_format((float) $line->quantity - $left, 3, '.', ''), '0'), '.') }}</td>
                <td class="py-2 text-end"><input type="number" step="0.001" min="0" max="{{ $left }}" name="quantities[{{ $line->id }}]" value="{{ old('quantities.'.$line->id) }}" @disabled($left <= 0) class="w-28 rounded-lg border border-slate-200 text-end"></td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <div class="grid sm:grid-cols-2 gap-4">
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Refund paid as') }}</label>
            <select name="refund_method" class="mt-1 w-full rounded-lg border border-slate-200">
                <option value="cash">{{ __('Cash from the till') }}</option>
                <option value="card">{{ __('Back to the card') }}</option>
                <option value="other">{{ __('Bank / other') }}</option>
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Reason') }} <span class="text-slate-400">({{ __('optional') }})</span></label>
            <input name="reason" value="{{ old('reason') }}" maxlength="255" class="mt-1 w-full rounded-lg border border-slate-200">
        </div>
    </div>
    <p class="text-xs text-slate-400">{{ __('Returned items go back into stock. A credit note is issued for the amount paid (after any line discount), and the refund is booked against the method you choose.') }}</p>
    <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800" @disabled(! $openShift)>{{ __('Record return & refund') }}</button>
</form>

@if ($sale->returns->isNotEmpty())
<div class="mt-6 bg-white rounded-xl border border-slate-100 p-6">
    <h3 class="text-sm font-semibold text-slate-900 mb-3">{{ __('Previous returns') }}</h3>
    <ul class="text-sm text-slate-600 space-y-1">
        @foreach ($sale->returns as $r)
            <li>{{ $r->created_at->format('Y-m-d H:i') }} — {{ number_format((float) $r->total, 2) }} — @if ($r->creditNote)<a class="text-brand-700 hover:underline" href="{{ route('app.credit-notes.show', $r->creditNote) }}">{{ $r->creditNote->credit_note_number }}</a>@endif</li>
        @endforeach
    </ul>
</div>
@endif
@endsection
