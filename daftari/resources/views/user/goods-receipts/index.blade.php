@extends('layouts.app')

@section('title', __('Goods receipts'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('Goods receipts') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Record what actually arrived against each purchase order. Open a purchase order and press "Receive goods".') }}</p>
    </div>
    <form method="GET" class="flex gap-2">
        <input type="text" name="q" value="{{ request('q') }}" placeholder="{{ __('Search receipts...') }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        <button class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Search') }}</button>
    </form>
</div>

<div class="bg-white rounded-xl border border-slate-100 overflow-hidden">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-start text-slate-500 border-b border-slate-100 bg-slate-50/60">
                <th class="py-3 px-4 font-medium text-start">{{ __('Receipt') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Date') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Purchase order') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Supplier') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Delivery note') }}</th>
                <th class="py-3 px-4 font-medium text-start">{{ __('Status') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($receipts as $receipt)
                <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50/50">
                    <td class="py-3 px-4"><a href="{{ route('app.goods-receipts.show', $receipt) }}" class="font-medium text-brand-700 hover:underline">{{ $receipt->receipt_number }}</a></td>
                    <td class="py-3 px-4">{{ $receipt->received_date->format('Y-m-d') }}</td>
                    <td class="py-3 px-4"><a href="{{ route('app.purchase-orders.show', $receipt->purchaseOrder) }}" class="text-brand-700 hover:underline">{{ $receipt->purchaseOrder->po_number }}</a></td>
                    <td class="py-3 px-4">{{ $receipt->supplier->display_name }}</td>
                    <td class="py-3 px-4 text-slate-500">{{ $receipt->delivery_note_reference ?: '—' }}</td>
                    <td class="py-3 px-4">
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $receipt->isVoid() ? 'bg-red-50 text-red-600' : 'bg-emerald-50 text-emerald-700' }}">{{ $receipt->isVoid() ? __('Void') : __('Received') }}</span>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-10 text-center text-slate-400">{{ __('No goods receipts yet.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $receipts->links() }}</div>
@endsection
