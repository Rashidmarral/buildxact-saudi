@extends('layouts.app')

@section('title', __('Reconcile supplier statement'))

@section('content')
@php $money = fn ($v) => \App\Support\Money::format((float) $v); @endphp
<div class="mb-6">
    <h1 class="text-2xl font-semibold text-slate-900">{{ __('Reconcile supplier statement') }}</h1>
    <p class="mt-1 text-sm text-slate-500">{{ __('Upload the statement your supplier sent and compare it with what your books say you owe them. Nothing is saved or posted — it shows what matches and what does not.') }}</p>
</div>

<form method="POST" action="{{ route('app.suppliers.reconcile.run') }}" enctype="multipart/form-data" class="mb-6 max-w-3xl space-y-4 rounded-2xl border border-slate-200 bg-white p-6">
    @csrf
    <div class="grid gap-4 sm:grid-cols-2">
        <div class="sm:col-span-2">
            <label class="block text-sm font-medium text-slate-700">{{ __('Supplier') }}</label>
            <select name="supplier_id" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
                <option value="">—</option>
                @foreach ($suppliers as $s)
                    <option value="{{ $s->id }}" @selected((int) old('supplier_id', $supplier->id ?? 0) === $s->id)>{{ $s->name }}</option>
                @endforeach
            </select>
            @error('supplier_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label class="block text-sm font-medium text-slate-700">{{ __('Supplier statement (CSV)') }}</label>
            <input type="file" name="file" accept=".csv,text/csv" required class="mt-1 w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-semibold">
            @error('file')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
            <p class="mt-1 text-xs text-slate-500">{{ __('Columns: date, reference, description, debit, credit — as the supplier shows them: debit is what they billed you, credit is what they received or credited. An "amount" column (positive = you owe more) also works.') }}
                <a href="{{ route('app.suppliers.reconcile.template') }}" class="font-semibold text-brand-700 hover:underline">{{ __('Download template') }}</a></p>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('From (optional)') }}</label>
            <input type="date" name="from" value="{{ old('from') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('To (optional)') }}</label>
            <input type="date" name="to" value="{{ old('to') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
            @error('to')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label class="block text-sm font-medium text-slate-700">{{ __('Closing balance on their statement (optional)') }}</label>
            <input type="number" step="0.01" name="their_closing" value="{{ old('their_closing') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm sm:w-64">
            <p class="mt-1 text-xs text-slate-500">{{ __('What they say you owe them at the end of the period.') }}</p>
        </div>
    </div>
    <button class="rounded-lg bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Compare') }}</button>
</form>

@if ($result)
    @php $r = $result; @endphp

    @if ($r['errors'])
        <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-xs text-amber-800">
            <p class="mb-1 font-semibold">{{ __('Please review:') }}</p>
            <ul class="list-disc ps-4 space-y-0.5">@foreach ($r['errors'] as $e)<li>{{ $e }}</li>@endforeach</ul>
        </div>
    @endif

    <div class="mb-6 grid gap-3 sm:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs text-slate-500">{{ __('Their activity') }}</div><div class="text-lg font-semibold">{{ $money($r['their_net']) }}</div></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs text-slate-500">{{ __('Your books') }}</div><div class="text-lg font-semibold">{{ $money($r['ours_net']) }}</div></div>
        <div class="rounded-xl border p-4 {{ abs($r['net_difference']) < 0.005 ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200 bg-amber-50' }}"><div class="text-xs text-slate-500">{{ __('Difference') }}</div><div class="text-lg font-semibold">{{ $money($r['net_difference']) }}</div></div>
        <div class="rounded-xl border border-slate-200 bg-white p-4"><div class="text-xs text-slate-500">{{ __('Matched lines') }}</div><div class="text-lg font-semibold">{{ count($r['matched']) }}</div></div>
    </div>

    <p class="mb-6 text-sm text-slate-600">
        {{ __('Period :from to :to. Your books opened at :open and closed at :close.', ['from' => $r['from']->toDateString(), 'to' => $r['to']->toDateString(), 'open' => $money($r['ours_opening']), 'close' => $money($r['ours_closing'])]) }}
        @if ($r['their_closing'] !== null)
            {{ __('They say you owe :theirs, so their closing balance differs from yours by :diff.', ['theirs' => $money($r['their_closing']), 'diff' => $money($r['closing_difference'])]) }}
        @endif
    </p>

    @if (abs($r['net_difference']) >= 0.005)
        <p class="mb-4 text-xs text-slate-500">{{ __('The difference of :d is made up of the amount differences plus the lines only on their statement, minus the lines only in your books (:e).', ['d' => $money($r['net_difference']), 'e' => $money($r['explained'])]) }}</p>
    @endif

    @if ($r['differences'])
        <h2 class="mb-2 mt-6 text-sm font-semibold text-slate-900">{{ __('Same document, different amount') }} ({{ count($r['differences']) }})</h2>
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white"><table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-left text-slate-500"><th class="px-4 py-2">{{ __('Their reference') }}</th><th class="px-4 py-2">{{ __('Your document') }}</th><th class="px-4 py-2 text-right">{{ __('Their amount') }}</th><th class="px-4 py-2 text-right">{{ __('Your amount') }}</th><th class="px-4 py-2 text-right">{{ __('Difference') }}</th></tr></thead>
            <tbody>@foreach ($r['differences'] as $d)
                <tr class="border-b border-slate-50"><td class="px-4 py-2">{{ $d['theirs']['reference'] }}<div class="text-xs text-slate-400">{{ $d['theirs']['date'] }}</div></td><td class="px-4 py-2">{{ $d['ours']['label'] }}<div class="text-xs text-slate-400">{{ $d['ours']['date']->toDateString() }}</div></td><td class="px-4 py-2 text-right">{{ $money($d['theirs']['amount']) }}</td><td class="px-4 py-2 text-right">{{ $money($d['ours']['amount']) }}</td><td class="px-4 py-2 text-right font-semibold text-amber-700">{{ $money($d['difference']) }}</td></tr>
            @endforeach</tbody>
        </table></div>
    @endif

    <h2 class="mb-2 mt-6 text-sm font-semibold text-slate-900">{{ __('On their statement but not in your books') }} ({{ count($r['their_only']) }})</h2>
    <p class="mb-2 text-xs text-slate-500">{{ __('A bill you have not recorded, or a payment or credit they applied that you did not.') }}</p>
    @if ($r['their_only'])
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white"><table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-left text-slate-500"><th class="px-4 py-2">{{ __('Date') }}</th><th class="px-4 py-2">{{ __('Reference') }}</th><th class="px-4 py-2">{{ __('Description') }}</th><th class="px-4 py-2 text-right">{{ __('Amount') }}</th></tr></thead>
            <tbody>@foreach ($r['their_only'] as $l)
                <tr class="border-b border-slate-50"><td class="px-4 py-2">{{ $l['date'] }}</td><td class="px-4 py-2">{{ $l['reference'] ?: '—' }}</td><td class="px-4 py-2">{{ $l['description'] ?: '—' }}</td><td class="px-4 py-2 text-right">{{ $money($l['amount']) }}</td></tr>
            @endforeach</tbody>
        </table></div>
    @else
        <p class="rounded-xl border border-dashed border-slate-300 bg-white p-4 text-sm text-slate-500">{{ __('Nothing.') }}</p>
    @endif

    <h2 class="mb-2 mt-6 text-sm font-semibold text-slate-900">{{ __('In your books but not on their statement') }} ({{ count($r['ours_only']) }})</h2>
    <p class="mb-2 text-xs text-slate-500">{{ __('A payment they have not received or applied yet, or a bill they have not sent you.') }}</p>
    @if ($r['ours_only'])
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white"><table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-left text-slate-500"><th class="px-4 py-2">{{ __('Date') }}</th><th class="px-4 py-2">{{ __('Document') }}</th><th class="px-4 py-2 text-right">{{ __('Amount') }}</th></tr></thead>
            <tbody>@foreach ($r['ours_only'] as $e)
                <tr class="border-b border-slate-50"><td class="px-4 py-2">{{ $e['date']->toDateString() }}</td><td class="px-4 py-2">{{ $e['label'] }}</td><td class="px-4 py-2 text-right">{{ $money($e['amount']) }}</td></tr>
            @endforeach</tbody>
        </table></div>
    @else
        <p class="rounded-xl border border-dashed border-slate-300 bg-white p-4 text-sm text-slate-500">{{ __('Nothing.') }}</p>
    @endif

    @if ($r['matched'])
        <details class="mt-6 rounded-xl border border-slate-200 bg-white p-4">
            <summary class="cursor-pointer text-sm font-semibold text-slate-900">{{ __('Matched lines') }} ({{ count($r['matched']) }})</summary>
            <table class="mt-3 w-full text-sm">
                <thead><tr class="border-b border-slate-100 text-left text-slate-500"><th class="px-3 py-2">{{ __('Their reference') }}</th><th class="px-3 py-2">{{ __('Your document') }}</th><th class="px-3 py-2">{{ __('Matched by') }}</th><th class="px-3 py-2 text-right">{{ __('Amount') }}</th></tr></thead>
                <tbody>@foreach ($r['matched'] as $m)
                    <tr class="border-b border-slate-50"><td class="px-3 py-2">{{ $m['theirs']['reference'] ?: '—' }}</td><td class="px-3 py-2">{{ $m['ours']['label'] }}</td><td class="px-3 py-2 text-xs text-slate-500">{{ $m['by'] === 'reference' ? __('Reference') : __('Amount and date') }}</td><td class="px-3 py-2 text-right">{{ $money($m['theirs']['amount']) }}</td></tr>
                @endforeach</tbody>
            </table>
        </details>
    @endif
@endif
@endsection
