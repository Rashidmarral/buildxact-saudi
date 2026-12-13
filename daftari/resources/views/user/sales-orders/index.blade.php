@extends('layouts.app')

@section('title', __('Sales Orders'))

@section('content')
@include('user.partials.saved-views')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <form method="GET" class="flex gap-2"><input name="q" value="{{ request('q') }}" placeholder="{{ __('Search order, PO or customer') }}" class="rounded-lg border border-slate-200 text-sm"><button class="rounded-lg border border-slate-200 px-3 py-1.5 text-sm">{{ __('Search') }}</button></form>
    <a href="{{ route('app.sales-orders.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New sales order') }}</a>
</div>
@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
<div class="bg-white rounded-xl border border-slate-100">
    @if ($orders->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No sales orders yet. Create one when a customer confirms an order, then invoice it in one or several parts.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100"><th class="px-6 py-3 font-medium">{{ __('Order') }}</th><th class="px-6 py-3 font-medium">{{ __('Customer') }}</th><th class="px-6 py-3 font-medium">{{ __('Date') }}</th><th class="px-6 py-3 font-medium">{{ __('Expected') }}</th><th class="px-6 py-3 font-medium text-right">{{ __('Total') }}</th><th class="px-6 py-3 font-medium">{{ __('Status') }}</th></tr></thead>
            <tbody>
            @foreach ($orders as $o)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-6 py-3 font-medium"><a class="text-brand-700 hover:underline" href="{{ route('app.sales-orders.show', $o) }}">{{ $o->order_number }}</a>@if ($o->customer_po)<span class="block text-xs text-slate-400">PO {{ $o->customer_po }}</span>@endif</td>
                    <td class="px-6 py-3">{{ $o->client->name }}</td>
                    <td class="px-6 py-3">{{ $o->order_date->format('Y-m-d') }}</td>
                    <td class="px-6 py-3">{{ $o->expected_date?->format('Y-m-d') ?? '—' }}</td>
                    <td class="px-6 py-3 text-right">{{ \App\Support\Money::format($o->total) }}</td>
                    <td class="px-6 py-3">{{ __(ucfirst(str_replace('_', ' ', $o->fulfilmentStatus()))) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <div class="p-4">{{ $orders->links() }}</div>
    @endif
</div>
@endsection
