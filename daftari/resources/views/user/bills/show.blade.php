@extends('layouts.app')

@section('title', $bill->bill_number)

@section('content')
<div class="flex items-center justify-between mb-6 print:hidden">
    <div class="flex items-center gap-3">
        <h2 class="text-lg font-semibold text-slate-900">{{ $bill->bill_number }}</h2>
        @include('user.bills.partials.status-badge', ['status' => $bill->status])
        @include('user.bills.partials.payment-status-badge', ['paymentStatus' => $bill->paymentStatus()])
    </div>
    <div class="flex items-center gap-3">
        @if ($bill->status === 'draft')
            <form method="POST" action="{{ route('app.bills.post', $bill) }}">
                @csrf
                <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Post bill') }}</button>
            </form>
        @elseif ($bill->status === 'pending_approval')
            <form method="POST" action="{{ route('app.bills.approve', $bill) }}">
                @csrf
                <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Approve & post') }}</button>
            </form>
            <form method="POST" action="{{ route('app.bills.reject', $bill) }}" onsubmit="return confirm('{{ __('Reject this bill? It will return to draft.') }}')">
                @csrf
                <button type="submit" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Reject') }}</button>
            </form>
        @endif
        @if (! in_array($bill->status, ['void', 'pending_approval'], true))
            <form method="POST" action="{{ route('app.bills.void', $bill) }}" onsubmit="return confirm('{{ __('Void this bill?') }}')">
                @csrf
                <button type="submit" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Void') }}</button>
            </form>
        @endif
        <a href="{{ route('app.payment-vouchers.create') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Record payment') }}</a>
        @if (! $bill->isFullyPaid() && $linkableVouchers->isNotEmpty())
            <button type="button" onclick="document.getElementById('link-payment-panel').classList.toggle('hidden')" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Link Existing Payment') }}</button>
        @endif
        @if ($bill->status === 'posted' && $bill->remainingReturnableTotal() > 0.01)
            <a href="{{ route('app.purchase-returns.create') }}?bill_id={{ $bill->id }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Issue purchase return') }}</a>
        @endif
        <a href="{{ route('app.bills.pdf', $bill) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download PDF') }}</a>
        <button onclick="window.print()" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Print / PDF') }}</button>
    </div>
</div>

@php
    $doc = [
        'type_label' => __('Bill'),
        'type_label_ar' => 'فاتورة مشتريات',
        'number' => $bill->bill_number,
        'date_label' => __('Bill date'),
        'date' => $bill->bill_date,
        'date2_label' => __('Due date'),
        'date2_label_ar' => 'الاستحقاق',
        'date2' => $bill->due_date,
        'ref_no' => $bill->supplier_reference,
        'party_label' => __('Supplier'),
        'party_label_ar' => 'المورد',
        'party' => $bill->supplier,
        'lines' => $bill->items,
        'currency' => $bill->currency,
        'subtotal' => $bill->subtotal,
        'discount_total' => $bill->discount_total,
        'discount_percent' => $bill->discount_type === 'percentage' ? $bill->discount_value : null,
        'vat_total' => $bill->vat_total,
        'total' => $bill->total,
        'extra_rows' => array_values(array_filter([
            $bill->currency !== $bill->company->currency ? [
                'label' => __(':currency equivalent (rate :rate)', ['currency' => $bill->company->currency, 'rate' => rtrim(rtrim(number_format($bill->exchange_rate, 6), '0'), '.')]),
                'value' => round($bill->total * $bill->exchange_rate, 2),
                'currency' => $bill->company->currency,
            ] : null,
            ['label' => __('Paid'), 'value' => $bill->amount_paid],
            \App\Support\Money::balanceRow($bill->balanceDue()),
        ])),
        'notes' => $bill->notes,
    ];
@endphp
<div class="bg-white rounded-xl border border-slate-100 p-8 print:border-0 print:shadow-none">
    @include('documents.print.body', ['doc' => $doc, 'company' => $bill->company, 'template' => $template])
</div>

@if ($bill->billPayments->isNotEmpty())
    @php $linkedVoucherNumbers = $bill->paymentAllocations->pluck('paymentVoucher.voucher_number', 'bill_payment_id'); @endphp
    <div class="bg-white rounded-xl border border-slate-100 p-6 mt-6 print:hidden">
        <h3 class="text-sm font-semibold text-slate-900 mb-2">{{ __('Payments') }}</h3>
        <ul class="text-sm text-slate-600 space-y-1">
            @foreach ($bill->billPayments as $payment)
                <li>
                    {{ $payment->paid_at->format('Y-m-d') }} — {{ \App\Support\Money::format($payment->amount) }}
                    @if ($linkedVoucherNumbers->has($payment->id))
                        <span class="ml-1 text-xs text-slate-400">{{ __('(linked from voucher :number)', ['number' => $linkedVoucherNumbers->get($payment->id)]) }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif

@if (! $bill->isFullyPaid() && $linkableVouchers->isNotEmpty())
    <div id="link-payment-panel" class="hidden bg-white rounded-xl border border-slate-100 p-6 mt-6 print:hidden">
        <h3 class="text-sm font-semibold text-slate-900 mb-1">{{ __('Link Existing Payment') }}</h3>
        <p class="text-xs text-slate-400 mb-4">{{ __('A Payment Voucher that was already paid to this supplier but never linked to this bill — linking it records this bill as paid without posting a second ledger entry; the voucher was already posted once when it was created.') }}</p>
        <form method="POST" action="{{ route('app.bills.link-payment', $bill) }}" class="space-y-3">
            @csrf
            <div class="divide-y divide-slate-100 border border-slate-100 rounded-lg">
                @foreach ($linkableVouchers as $voucher)
                    <label class="flex items-center justify-between gap-3 p-3 text-sm cursor-pointer hover:bg-slate-50">
                        <span class="flex items-center gap-3">
                            <input type="checkbox" name="payment_voucher_id[]" value="{{ $voucher->id }}">
                            <span>
                                <span class="font-medium text-slate-900">{{ $voucher->voucher_number }}</span>
                                <span class="text-slate-400">— {{ $voucher->payee_name }} · {{ $voucher->date->format('Y-m-d') }}</span>
                            </span>
                        </span>
                        <span class="font-semibold text-slate-900">{{ \App\Support\Money::format($voucher->amount) }}</span>
                    </label>
                @endforeach
            </div>
            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Link selected payment(s)') }}</button>
        </form>
    </div>
@endif

<div class="bg-white rounded-xl border border-slate-100 p-6 mt-6 print:hidden">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <h3 class="font-semibold text-slate-900">{{ __('Attachments') }}</h3>
        <button type="button" onclick="document.getElementById('attach-file-input').click()" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Attach file') }}</button>
        <form method="POST" action="{{ route('app.bills.attachments.store', $bill) }}" enctype="multipart/form-data" id="attach-file-form" class="hidden">
            @csrf
            <input type="file" name="file" id="attach-file-input" onchange="document.getElementById('attach-file-form').submit()">
        </form>
    </div>

    @if ($bill->attachments->isEmpty())
        <p class="text-sm text-slate-400">{{ __('No attachments') }}</p>
    @else
        <ul class="divide-y divide-slate-50">
            @foreach ($bill->attachments as $attachment)
                <li class="flex items-center justify-between py-2 text-sm">
                    <a href="{{ Storage::url($attachment->path) }}" target="_blank" class="text-brand-700 hover:underline">{{ $attachment->original_name }}</a>
                    <div class="flex items-center gap-3 text-slate-400">
                        <span>{{ $attachment->humanSize() }}</span>
                        <form method="POST" action="{{ route('app.bills.attachments.destroy', [$bill, $attachment]) }}" onsubmit="return confirm('{{ __('Remove this attachment?') }}')">
                            @csrf @method('DELETE')
                            <button type="submit" class="text-red-600 hover:underline">{{ __('Remove') }}</button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</div>
@endsection
