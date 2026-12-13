@extends('layouts.app')

@section('title', __('Receive goods'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('Receive goods') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Recording a delivery against :number from :supplier', ['number' => $order->po_number, 'supplier' => $order->supplier->display_name]) }}</p>
    </div>
    <a href="{{ route('app.purchase-orders.show', $order) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Cancel') }}</a>
</div>

@if ($errors->any())
    <div class="mb-6 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">
        <ul class="list-disc ps-5 space-y-1">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif

<form method="POST" action="{{ route('app.goods-receipts.store', $order) }}" class="space-y-6">
    @csrf
    <div class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-3 gap-5">
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Received date') }}</label>
            <input type="date" name="received_date" value="{{ old('received_date', now()->toDateString()) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Supplier delivery note no.') }}</label>
            <input type="text" name="delivery_note_reference" value="{{ old('delivery_note_reference') }}" maxlength="100" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Notes') }}</label>
            <input type="text" name="notes" value="{{ old('notes') }}" maxlength="2000" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <h2 class="font-semibold text-slate-900 mb-1">{{ __('Lines received') }}</h2>
        <p class="text-sm text-slate-500 mb-4">{{ __('Enter the quantity that arrived on this delivery. It is capped at what is still outstanding on each line.') }}</p>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-slate-500 border-b border-slate-100">
                        <th class="py-2 pe-3 font-medium text-start">{{ __('Description') }}</th>
                        <th class="py-2 pe-3 font-medium text-end">{{ __('Ordered') }}</th>
                        <th class="py-2 pe-3 font-medium text-end">{{ __('Already received') }}</th>
                        <th class="py-2 pe-3 font-medium text-end">{{ __('Outstanding') }}</th>
                        <th class="py-2 font-medium w-32 text-start">{{ __('Received now') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($order->items as $index => $item)
                        @php($outstanding = $item->receivableQuantity())
                        <tr class="border-b border-slate-50 last:border-0 {{ $outstanding <= 0.01 ? 'opacity-40' : '' }}">
                            <td class="py-2 pe-3">
                                {{ $item->description }}
                                <input type="hidden" name="items[{{ $index }}][purchase_order_item_id]" value="{{ $item->id }}">
                            </td>
                            <td class="py-2 pe-3 text-end">{{ rtrim(rtrim(number_format($item->quantity, 2), '0'), '.') }}</td>
                            <td class="py-2 pe-3 text-end">{{ rtrim(rtrim(number_format($item->receivedQuantity(), 2), '0'), '.') }}</td>
                            <td class="py-2 pe-3 text-end">{{ rtrim(rtrim(number_format($outstanding, 2), '0'), '.') }}</td>
                            <td class="py-2">
                                <input type="number" step="0.01" min="0" max="{{ $outstanding }}" value="{{ old('items.'.$index.'.quantity', $outstanding) }}" name="items[{{ $index }}][quantity]" {{ $outstanding <= 0.01 ? 'readonly' : '' }} class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div class="flex justify-end">
        <button type="submit" class="rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Record receipt') }}</button>
    </div>
</form>
@endsection
