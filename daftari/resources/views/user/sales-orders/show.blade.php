@extends('layouts.app')

@section('title', $order->order_number)

@section('content')
@php $state = $order->fulfilmentStatus(); @endphp
@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div><h1 class="text-xl font-semibold text-slate-900">{{ $order->order_number }}</h1>
        <p class="text-sm text-slate-500">{{ $order->client->name }} · {{ $order->order_date->format('Y-m-d') }}@if ($order->customer_po) · PO {{ $order->customer_po }}@endif · <span class="font-medium">{{ __(ucfirst(str_replace('_', ' ', $state))) }}</span></p></div>
    <div class="flex gap-2">
        <a href="{{ route('app.sales-orders.duplicate', $order) }}" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold">{{ __('Duplicate') }}</a>
        <a href="{{ route('app.sales-orders.pdf', $order) }}" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold">{{ __('Download PDF') }}</a>
        @if (! in_array($order->status, ['draft', 'cancelled']))
            <form method="POST" action="{{ route('app.sales-orders.email', $order) }}" data-confirm="{{ __('Email this document to the client?') }}">@csrf<button class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold">{{ $order->emailed_at ? __('Email again') : __('Email to client') }}</button></form>
        @endif
        @if ($order->status === 'draft')
            <a href="{{ route('app.sales-orders.edit', $order) }}" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold">{{ __('Edit') }}</a>
            <form method="POST" action="{{ route('app.sales-orders.confirm', $order) }}">@csrf<button class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-semibold text-white">{{ __('Confirm order') }}</button></form>
            <form method="POST" action="{{ route('app.sales-orders.destroy', $order) }}" data-confirm="{{ __('Delete this draft?') }}">@csrf @method('DELETE')<button class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-semibold text-red-600">{{ __('Delete') }}</button></form>
        @elseif ($order->status === 'confirmed')
            @if (auth()->user()->company->delivery_from_orders_enabled)
                <a href="{{ route('app.delivery-notes.create', ['sales_order_id' => $order->id]) }}" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold">{{ __('Create delivery note') }}</a>
            @endif
            <form method="POST" action="{{ route('app.sales-orders.cancel', $order) }}" data-confirm="{{ __('Cancel this sales order?') }}">@csrf<button class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-semibold text-red-600">{{ __('Cancel order') }}</button></form>
        @endif
    </div>
</div>

<form method="POST" action="{{ route('app.sales-orders.invoice', $order) }}" class="bg-white rounded-xl border border-slate-100">
    @csrf
    <table class="w-full text-sm">
        <thead><tr class="text-left text-slate-500 border-b border-slate-100"><th class="px-4 py-3 font-medium">{{ __('Item') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Ordered') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Invoiced') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Left') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Unit price') }}</th><th class="px-4 py-3 font-medium text-right">{{ __('Total') }}</th>@if ($order->status === 'confirmed')<th class="px-4 py-3 font-medium w-32">{{ __('Invoice now') }}</th>@endif</tr></thead>
        <tbody>
        @foreach ($order->items as $l)
            @php $left = $l->remainingQuantity(); @endphp
            <tr class="border-b border-slate-50 last:border-0">
                <td class="px-4 py-3">{{ $l->description }}</td>
                <td class="px-4 py-3 text-right">{{ rtrim(rtrim(number_format($l->quantity, 3), '0'), '.') }}</td>
                <td class="px-4 py-3 text-right">{{ rtrim(rtrim(number_format($l->invoicedQuantity(), 3), '0'), '.') ?: '0' }}</td>
                <td class="px-4 py-3 text-right">{{ rtrim(rtrim(number_format($left, 3), '0'), '.') ?: '0' }}</td>
                <td class="px-4 py-3 text-right">
                    @if ($l->hasLineDiscount())
                        <span class="block text-xs text-slate-400 line-through">{{ \App\Support\Money::format($l->list_price) }}</span>
                        <span class="block text-xs text-emerald-700">-{{ \App\Support\Money::format($l->discountPerUnit()) }}</span>
                    @endif
                    {{ \App\Support\Money::format($l->unit_price) }}
                </td>
                <td class="px-4 py-3 text-right">{{ \App\Support\Money::format($l->line_total) }}</td>
                @if ($order->status === 'confirmed')<td class="px-4 py-3"><input type="number" step="0.001" min="0" max="{{ $left }}" name="qty[{{ $l->id }}]" value="{{ $left }}" class="w-full rounded-lg border border-slate-200 text-right" @disabled($left <= 0)></td>@endif
            </tr>
        @endforeach
        </tbody>
        <tfoot><tr><td colspan="5" class="px-4 py-3 text-right font-semibold">{{ __('Order total (incl. VAT)') }}</td><td class="px-4 py-3 text-right font-bold">{{ \App\Support\Money::format($order->total) }}</td>@if ($order->status === 'confirmed')<td></td>@endif</tr></tfoot>
    </table>
    @if ($order->status === 'confirmed' && $state !== 'invoiced')
        <div class="border-t border-slate-100 p-4"><button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Create draft invoice') }}</button>
        <span class="ms-2 text-xs text-slate-400">{{ __('Set a quantity per line to invoice the order in parts. Nothing is posted until you send the invoice.') }}</span></div>
    @endif
</form>

@if ($order->invoices->isNotEmpty())
    <div class="mt-6 bg-white rounded-xl border border-slate-100 p-6"><h2 class="text-sm font-semibold mb-3">{{ __('Invoices from this order') }}</h2>
        <ul class="text-sm space-y-1">@foreach ($order->invoices as $inv)<li><a class="text-brand-700 hover:underline" href="{{ route('app.invoices.show', $inv) }}">{{ $inv->invoice_number }}</a> · {{ __(ucfirst($inv->status)) }} · {{ \App\Support\Money::format($inv->total) }}</li>@endforeach</ul></div>
@endif
@include('partials.document-comments', ['model' => $order])
@include('partials.document-history', ['model' => $order])
@endsection
