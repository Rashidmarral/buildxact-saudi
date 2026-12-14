@extends('layouts.app')

@section('title', __('Retention register'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-semibold text-slate-900">{{ __('Retention register') }}</h1>
    <p class="mt-1 text-sm text-slate-500">{{ __('Money customers have held back from your invoices until handover or the end of the defect period, and have not paid yet. To collect it, record a payment on the invoice for the retention amount.') }}</p>
</div>

<div class="mb-6 rounded-xl border border-slate-200 bg-white p-4">
    <div class="text-xs text-slate-500">{{ __('Total retention held') }}</div>
    <div class="text-2xl font-semibold text-slate-900">{{ \App\Support\Money::format($grandTotal) }}</div>
</div>

@forelse ($byClient as $name => $group)
    <div class="mb-4 overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <div class="flex items-center justify-between border-b border-slate-100 px-4 py-3">
            <div class="font-semibold text-slate-900">{{ $name }}</div>
            <div class="text-sm font-semibold text-slate-700">{{ \App\Support\Money::format($group['total']) }}</div>
        </div>
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-left text-slate-500">
                <th class="px-4 py-2 font-medium">{{ __('Invoice') }}</th>
                <th class="px-4 py-2 font-medium">{{ __('Issued') }}</th>
                <th class="px-4 py-2 font-medium text-right">{{ __('Held for') }}</th>
                <th class="px-4 py-2 font-medium text-right">{{ __('Retention %') }}</th>
                <th class="px-4 py-2 font-medium text-right">{{ __('Held') }}</th>
            </tr></thead>
            <tbody>
                @foreach ($group['rows'] as $r)
                    <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                        <td class="px-4 py-2"><a href="{{ route('app.invoices.show', $r['invoice']) }}" class="font-medium text-brand-700 hover:underline">{{ $r['invoice']->invoice_number }}</a></td>
                        <td class="px-4 py-2 text-slate-500">{{ \App\Support\PlatformFormat::date($r['invoice']->issue_date) }}</td>
                        <td class="px-4 py-2 text-right text-slate-500">{{ __(':n days', ['n' => $r['days']]) }}</td>
                        <td class="px-4 py-2 text-right text-slate-500">{{ rtrim(rtrim(number_format((float) $r['invoice']->retention_rate, 2), '0'), '.') }}%</td>
                        <td class="px-4 py-2 text-right font-medium">{{ number_format($r['held'], 2) }} {{ $r['invoice']->currency }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@empty
    <div class="rounded-xl border border-dashed border-slate-300 bg-white p-10 text-center text-sm text-slate-500">{{ __('No retention is being held right now.') }}</div>
@endforelse
@endsection
