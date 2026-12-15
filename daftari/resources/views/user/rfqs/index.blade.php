@extends('layouts.app')

@section('title', __('Requests for quotation'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <p class="text-sm text-slate-500">{{ __('Ask several suppliers to price the same items, compare their answers, then start a purchase order from the best one.') }}</p>
    <a href="{{ route('app.rfqs.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New request') }}</a>
</div>

<div class="flex flex-wrap items-center gap-2 mb-6 text-sm">
    @foreach (['' => __('All').' ('.$counts['all'].')', 'draft' => __('Draft').' ('.$counts['draft'].')', 'sent' => __('Sent').' ('.$counts['sent'].')', 'awarded' => __('Awarded').' ('.$counts['awarded'].')', 'cancelled' => __('Cancelled').' ('.$counts['cancelled'].')'] as $value => $label)
        <a href="{{ route('app.rfqs.index', array_filter(['status' => $value ?: null])) }}" class="rounded-full border px-3 py-1 {{ request('status', '') === $value ? 'border-brand-500 text-brand-700 bg-brand-50' : 'border-slate-200 text-slate-500 hover:border-slate-300' }}">{{ $label }}</a>
    @endforeach
</div>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($rfqs->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No requests for quotation yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-start text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium text-start">{{ __('Number') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Title') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Suppliers') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Quotes in') }}</th>
                    <th class="px-6 py-3 font-medium text-start">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rfqs as $rfq)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-6 py-3"><a href="{{ route('app.rfqs.show', $rfq) }}" class="font-semibold text-brand-700 hover:underline">{{ $rfq->rfq_number }}</a></td>
                        <td class="px-6 py-3 text-slate-700">{{ $rfq->title }}</td>
                        <td class="px-6 py-3 text-slate-600">{{ $rfq->invitations->count() }}</td>
                        <td class="px-6 py-3 text-slate-600">{{ $rfq->invitations->where('status', 'quoted')->count() }}</td>
                        <td class="px-6 py-3">
                            <span class="rounded-full px-2.5 py-0.5 text-xs font-medium {{ ['draft' => 'bg-slate-100 text-slate-600', 'sent' => 'bg-blue-100 text-blue-700', 'awarded' => 'bg-green-100 text-green-700', 'cancelled' => 'bg-red-100 text-red-700'][$rfq->status] }}">{{ __(ucfirst($rfq->status)) }}</span>
                            @if ($rfq->awardedSupplier)<span class="ms-2 text-xs text-slate-500">{{ $rfq->awardedSupplier->name }}</span>@endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div class="px-6 py-3">{{ $rfqs->links() }}</div>
    @endif
</div>
@endsection
