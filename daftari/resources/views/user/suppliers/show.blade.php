@extends('layouts.app')

@section('title', $supplier->name)

@section('content')
@php $money = fn ($v) => \App\Support\Money::format($v); @endphp
<div class="mb-6 flex flex-wrap items-start justify-between gap-3">
    <div>
        <h1 class="text-xl font-semibold text-slate-900">{{ $supplier->name }}</h1>
        <p class="mt-1 text-sm text-slate-500">
            {{ $supplier->supplier_code }}
            @if ($supplier->vat_number) · {{ __('VAT') }} {{ $supplier->vat_number }} @endif
            @php($avg = $supplier->averageRating())
            @if ($avg !== null) · ★ {{ number_format($avg, 1) }} @endif
        </p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        <a href="{{ route('app.bills.create') }}?supplier_id={{ $supplier->id }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('New bill') }}</a>
        <a href="{{ route('app.suppliers.edit', $supplier) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Edit') }}</a>
    </div>
</div>

<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
    @include('user.partials.overview-card', ['label' => __('Total billed'), 'value' => $money($overview['billed']), 'hint' => trans_choice(':n bill|:n bills', $overview['bill_count'], ['n' => $overview['bill_count']])])
    @include('user.partials.overview-card', ['label' => __('We owe'), 'value' => $money($overview['outstanding']), 'tone' => $overview['outstanding'] > 0.004 ? 'text-slate-900' : 'text-slate-400'])
    @include('user.partials.overview-card', ['label' => __('Overdue'), 'value' => $money($overview['overdue']), 'tone' => $overview['overdue'] > 0.004 ? 'text-red-600' : 'text-slate-400', 'hint' => $overview['overdue_count'] ? trans_choice(':n overdue bill|:n overdue bills', $overview['overdue_count'], ['n' => $overview['overdue_count']]) : __('Nothing overdue')])
    @include('user.partials.overview-card', ['label' => __('Last bill'), 'value' => $overview['last_bill_date']?->format('Y-m-d') ?? '—'])
</div>

<div class="mt-6 grid gap-6 lg:grid-cols-3">
    <div class="lg:col-span-2 overflow-hidden rounded-2xl border border-slate-200/70 bg-white shadow-sm">
        <h2 class="border-b border-slate-100 px-5 py-3 text-sm font-semibold text-slate-700">{{ __('Recent bills') }}</h2>
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500">
                    <th class="px-5 py-2 font-medium">{{ __('Number') }}</th>
                    <th class="px-5 py-2 font-medium">{{ __('Date') }}</th>
                    <th class="px-5 py-2 font-medium">{{ __('Due') }}</th>
                    <th class="px-5 py-2 font-medium text-end">{{ __('Total') }}</th>
                    <th class="px-5 py-2 font-medium text-end">{{ __('Balance') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($overview['recent'] as $bill)
                    <tr class="border-t border-slate-50 hover:bg-slate-50">
                        <td class="px-5 py-2"><a href="{{ route('app.bills.show', $bill) }}" class="font-medium text-brand-700 hover:underline">{{ $bill->bill_number }}</a></td>
                        <td class="px-5 py-2 text-slate-500">{{ $bill->bill_date?->format('Y-m-d') }}</td>
                        <td class="px-5 py-2 {{ $bill->balanceDue() > 0.004 && $bill->due_date && $bill->due_date->isPast() ? 'text-red-600 font-medium' : 'text-slate-500' }}">{{ $bill->due_date?->format('Y-m-d') ?? '—' }}</td>
                        <td class="px-5 py-2 text-end">{{ $money($bill->total) }}</td>
                        <td class="px-5 py-2 text-end">{{ $bill->balanceDue() > 0.004 ? $money($bill->balanceDue()) : '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-5 py-8 text-center text-slate-400">{{ __('No bills from this supplier yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="rounded-2xl border border-slate-200/70 bg-white p-5 text-sm shadow-sm">
        <h2 class="mb-2 text-sm font-semibold text-slate-700">{{ __('Contact') }}</h2>
        <dl class="space-y-1 text-slate-600">
            @if ($supplier->email)<div>{{ $supplier->email }}</div>@endif
            @if ($supplier->phone || $supplier->mobile)<div>{{ $supplier->mobile ?: $supplier->phone }}</div>@endif
            @if ($supplier->payment_terms_days !== null)<div class="text-slate-500">{{ __('Payment terms') }}: {{ $supplier->payment_terms_days }} {{ __('days') }}</div>@endif
            @if (! $supplier->email && ! $supplier->phone && ! $supplier->mobile)<div class="text-slate-400">{{ __('No contact details saved.') }}</div>@endif
        </dl>
        @if ($supplier->notes)
            <p class="mt-3 whitespace-pre-line border-t border-slate-100 pt-3 text-slate-600">{{ $supplier->notes }}</p>
        @endif
    </div>
</div>
@endsection
