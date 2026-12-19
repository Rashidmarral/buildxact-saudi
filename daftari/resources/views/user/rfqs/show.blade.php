@extends('layouts.app')

@section('title', $rfq->rfq_number)

@section('content')
@php
    $open = in_array($rfq->status, ['draft', 'sent'], true);
    $rows = $comparison['rows'];
    $fmt = fn ($n) => number_format((float) $n, 2);
@endphp

@if ($errors->any())
    <div class="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"><ul class="list-disc ps-4">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif

<div class="flex flex-wrap items-start justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $rfq->rfq_number }} — {{ $rfq->title }}</h1>
        <p class="text-sm text-slate-500 mt-1">
            {{ __(ucfirst($rfq->status)) }}
            @if ($rfq->needed_by_date) &middot; {{ __('Needed by') }} {{ $rfq->needed_by_date->format('Y-m-d') }} @endif
            @if ($rfq->response_deadline) &middot; {{ __('Reply by') }} {{ $rfq->response_deadline->format('Y-m-d') }} @endif
            @if ($rfq->requisition) &middot; {{ __('From requisition :n', ['n' => $rfq->requisition->requisition_number]) }} @endif
            @if ($rfq->purchaseOrder) &middot; <a class="text-brand-700 hover:underline" href="{{ route('app.purchase-orders.show', $rfq->purchaseOrder) }}">{{ $rfq->purchaseOrder->po_number }}</a> @endif
        </p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        @if ($rfq->status === 'draft')
            <a href="{{ route('app.rfqs.edit', $rfq) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Edit') }}</a>
        @endif
        @if ($open)
            <form method="POST" action="{{ route('app.rfqs.send', $rfq) }}" data-confirm="{{ __('Email this request to the suppliers?') }}">@csrf
                <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ $rfq->status === 'sent' ? __('Send again') : __('Send to suppliers') }}</button>
            </form>
            <form method="POST" action="{{ route('app.rfqs.cancel', $rfq) }}" data-confirm="{{ __('Cancel this request?') }}">@csrf
                <button class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Cancel request') }}</button>
            </form>
        @endif
        @if ($rfq->status === 'draft')
            <form method="POST" action="{{ route('app.rfqs.destroy', $rfq) }}" data-confirm="{{ __('Delete this draft?') }}">@csrf @method('DELETE')
                <button class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-600 hover:bg-red-50">{{ __('Delete') }}</button>
            </form>
        @endif
    </div>
</div>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto mb-6">
    <table class="w-full text-sm">
        <thead>
            <tr class="border-b border-slate-100 text-slate-500">
                <th class="px-4 py-3 font-medium text-start">{{ __('Item') }}</th>
                <th class="px-4 py-3 font-medium text-end">{{ __('Qty') }}</th>
                @foreach ($rows as $row)
                    <th class="px-4 py-3 font-medium text-end">
                        {{ $row['invite']->supplier?->name }}
                        <div class="text-[11px] font-normal text-slate-400">{{ __(ucfirst($row['invite']->status)) }}</div>
                    </th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($rfq->items as $line)
                <tr class="border-b border-slate-50">
                    <td class="px-4 py-2 text-slate-700">{{ $line->description }}</td>
                    <td class="px-4 py-2 text-end text-slate-600">{{ rtrim(rtrim(number_format((float) $line->quantity, 3, '.', ''), '0'), '.') }} {{ $line->unit?->label() }}</td>
                    @foreach ($rows as $inviteId => $row)
                        @php $price = $row['prices'][$line->id] ?? null; $best = ($comparison['lowest_line'][$line->id] ?? null) === $inviteId && count($rows) > 1; @endphp
                        <td class="px-4 py-2 text-end {{ $best ? 'font-semibold text-green-700' : 'text-slate-700' }}">{{ $price === null ? '—' : $fmt($price) }}</td>
                    @endforeach
                </tr>
            @endforeach
            <tr class="bg-slate-50">
                <td class="px-4 py-3 font-semibold text-slate-800" colspan="2">{{ __('Total (quoted lines)') }}</td>
                @foreach ($rows as $inviteId => $row)
                    <td class="px-4 py-3 text-end font-semibold {{ $comparison['lowest_invite_id'] === $inviteId && count($rows) > 1 ? 'text-green-700' : 'text-slate-800' }}">
                        {{ $row['invite']->status === 'quoted' ? $fmt($row['total']) : '—' }}
                        @if ($row['invite']->status === 'quoted' && ! $row['complete'])<div class="text-[10px] font-normal text-amber-600">{{ __('Not every line quoted') }}</div>@endif
                        @if ($comparison['lowest_invite_id'] === $inviteId && count($rows) > 1)<div class="text-[10px] font-normal text-green-700">{{ __('Lowest complete quote') }}</div>@endif
                    </td>
                @endforeach
            </tr>
            <tr>
                <td class="px-4 py-2 text-xs text-slate-500" colspan="2">{{ __('Delivery / valid until') }}</td>
                @foreach ($rows as $row)
                    <td class="px-4 py-2 text-end text-xs text-slate-500">
                        {{ $row['invite']->delivery_days !== null ? $row['invite']->delivery_days.' '.__('days') : '—' }}
                        @if ($row['invite']->valid_until) · {{ $row['invite']->valid_until->format('Y-m-d') }} @endif
                    </td>
                @endforeach
            </tr>
        </tbody>
    </table>
</div>

<div class="grid lg:grid-cols-2 gap-5">
    @foreach ($rows as $inviteId => $row)
        @php $invite = $row['invite']; @endphp
        <div class="bg-white rounded-xl border {{ $rfq->awarded_supplier_id === $invite->supplier_id ? 'border-green-300' : 'border-slate-100' }} p-5">
            <div class="flex items-start justify-between gap-3 mb-3">
                <div>
                    <p class="font-semibold text-slate-900">{{ $invite->supplier?->name }}</p>
                    <p class="text-xs text-slate-500">
                        {{ $invite->emailed_at ? __('Emailed :date', ['date' => $invite->emailed_at->format('Y-m-d')]) : __('Not emailed') }}
                        @if ($invite->quote_reference) · {{ $invite->quote_reference }} @endif
                    </p>
                </div>
                @if ($open)
                    <div class="flex items-center gap-2">
                        @if ($invite->status === 'quoted')
                            <form method="POST" action="{{ route('app.rfqs.award', $rfq) }}" data-confirm="{{ __('Start a purchase order with this supplier?') }}">@csrf
                                <input type="hidden" name="invite_id" value="{{ $invite->id }}">
                                <button class="rounded-lg bg-green-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-green-700">{{ __('Award & create order') }}</button>
                            </form>
                        @endif
                        @if ($invite->status !== 'declined')
                            <form method="POST" action="{{ route('app.rfqs.decline', [$rfq, $invite]) }}" data-confirm="{{ __('Mark this supplier as declined?') }}">@csrf
                                <button class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600">{{ __('Declined') }}</button>
                            </form>
                        @endif
                    </div>
                @endif
            </div>

            @if ($open)
                <details>
                    <summary class="cursor-pointer text-sm font-semibold text-brand-700">{{ $invite->status === 'quoted' ? __('Edit quote') : __('Record quote') }}</summary>
                    <form method="POST" action="{{ route('app.rfqs.quote', [$rfq, $invite]) }}" class="mt-3 space-y-3">
                        @csrf
                        @foreach ($rfq->items as $line)
                            <div class="grid grid-cols-3 gap-2 items-center">
                                <span class="col-span-2 text-xs text-slate-600 truncate">{{ $line->description }}</span>
                                <input type="number" step="0.01" min="0" name="prices[{{ $line->id }}]" value="{{ $row['prices'][$line->id] ?? '' }}" placeholder="{{ __('Unit price') }}" class="rounded-lg border border-slate-200 px-2 py-1.5 text-sm">
                            </div>
                        @endforeach
                        <div class="grid grid-cols-3 gap-2">
                            <input type="text" name="quote_reference" value="{{ $invite->quote_reference }}" placeholder="{{ __('Their quote no.') }}" class="rounded-lg border border-slate-200 px-2 py-1.5 text-sm">
                            <input type="date" name="valid_until" value="{{ optional($invite->valid_until)->format('Y-m-d') }}" class="rounded-lg border border-slate-200 px-2 py-1.5 text-sm">
                            <input type="number" min="0" name="delivery_days" value="{{ $invite->delivery_days }}" placeholder="{{ __('Delivery days') }}" class="rounded-lg border border-slate-200 px-2 py-1.5 text-sm">
                        </div>
                        <textarea name="notes" rows="2" placeholder="{{ __('Notes') }}" class="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-sm">{{ $invite->notes }}</textarea>
                        <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save quote') }}</button>
                    </form>
                </details>
            @elseif ($invite->notes)
                <p class="text-xs text-slate-500">{{ $invite->notes }}</p>
            @endif
        </div>
    @endforeach
</div>
@endsection
