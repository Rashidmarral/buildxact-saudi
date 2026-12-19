@extends('layouts.app')

@section('title', $receipt->receipt_number)

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $receipt->receipt_number }}
            <span class="ms-2 rounded-full px-2.5 py-0.5 align-middle text-xs font-semibold {{ $receipt->isVoid() ? 'bg-red-50 text-red-600' : 'bg-emerald-50 text-emerald-700' }}">{{ $receipt->isVoid() ? __('Void') : __('Received') }}</span>
        </h1>
        <p class="text-sm text-slate-500 mt-1">
            {{ __('Against') }} <a href="{{ route('app.purchase-orders.show', $receipt->purchaseOrder) }}" class="text-brand-700 hover:underline">{{ $receipt->purchaseOrder->po_number }}</a>
            &middot; {{ $receipt->supplier->display_name }} &middot; {{ $receipt->received_date->format('Y-m-d') }}
        </p>
    </div>
    <div class="flex gap-2">
        <a href="{{ route('app.goods-receipts.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('All receipts') }}</a>
        @unless ($receipt->isVoid())
            <form method="POST" action="{{ route('app.goods-receipts.void', $receipt) }}" data-confirm="{{ __('Void this goods receipt?') }}">
                @csrf
                <button type="submit" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Void') }}</button>
            </form>
        @endunless
    </div>
</div>

@if ($errors->any())
    <div class="mb-6 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
@endif
@if (session('status'))
    <div class="mb-6 rounded-xl border border-emerald-100 bg-emerald-50 p-4 text-sm text-emerald-700">{{ session('status') }}</div>
@endif

<div class="bg-white rounded-xl border border-slate-100 p-6">
    <div class="grid sm:grid-cols-3 gap-4 text-sm mb-6">
        <div><span class="text-slate-400">{{ __('Delivery note') }}</span><div class="font-medium text-slate-800">{{ $receipt->delivery_note_reference ?: '—' }}</div></div>
        <div><span class="text-slate-400">{{ __('Received by') }}</span><div class="font-medium text-slate-800">{{ $receipt->receiver?->name ?: '—' }}</div></div>
        <div><span class="text-slate-400">{{ __('Notes') }}</span><div class="font-medium text-slate-800">{{ $receipt->notes ?: '—' }}</div></div>
    </div>
    <table class="w-full text-sm">
        <thead>
            <tr class="text-slate-500 border-b border-slate-100">
                <th class="py-2 font-medium text-start">{{ __('Description') }}</th>
                <th class="py-2 font-medium text-end">{{ __('Quantity received') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($receipt->items as $line)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="py-2">{{ $line->purchaseOrderItem?->description }}</td>
                    <td class="py-2 text-end">{{ rtrim(rtrim(number_format($line->quantity, 2), '0'), '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endsection
