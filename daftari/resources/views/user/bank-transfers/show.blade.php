@extends('layouts.app')

@section('title', __('Transfer'))

@php
    $kind = $transfer->kind();
    $kindLabel = match ($kind) {
        'withdrawal' => __('Withdrawal'),
        'deposit' => __('Deposit'),
        default => __('Transfer'),
    };
@endphp

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div class="flex items-center gap-3">
        <h2 class="text-lg font-semibold text-slate-900">{{ $kindLabel }}</h2>
        <span class="inline-block rounded-full bg-slate-100 text-slate-600 text-xs font-medium px-2.5 py-1">{{ \App\Support\PlatformFormat::date($transfer->date) }}</span>
        @if ($transfer->status === 'void')
            <span class="inline-block rounded-full bg-red-50 text-red-600 text-xs font-medium px-2.5 py-1">{{ __('Void') }}</span>
        @elseif ($transfer->status === 'pending_approval')
            <span class="inline-block rounded-full bg-amber-50 text-amber-700 text-xs font-medium px-2.5 py-1">{{ __('Awaiting approval') }}</span>
        @elseif ($transfer->status === 'rejected')
            <span class="inline-block rounded-full bg-red-50 text-red-600 text-xs font-medium px-2.5 py-1">{{ __('Rejected') }}</span>
        @else
            <span class="inline-block rounded-full bg-brand-50 text-brand-700 text-xs font-medium px-2.5 py-1">{{ __('Issued') }}</span>
        @endif
    </div>
    <div class="flex items-center gap-3">
        @if ($transfer->status === 'issued')
            <a href="{{ route('app.bank-transfers.edit', $transfer) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Edit') }}</a>
            <form method="POST" action="{{ route('app.bank-transfers.void', $transfer) }}" data-confirm="{{ __('Void this transfer? This reverses its ledger entry and removes it from account balances — it stays visible, marked as void.') }}">
                @csrf
                <button type="submit" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Void') }}</button>
            </form>
        @elseif ($transfer->status === 'pending_approval')
            @php($approvalStep = app(\App\Services\ApprovalChainService::class)->currentStep($transfer))
            @if ($approvalStep && app(\App\Services\ApprovalChainService::class)->canActOn($approvalStep, auth()->user()))
                <form method="POST" action="{{ route('app.bank-transfers.approve', $transfer) }}" data-confirm="{{ __('Approve this transfer? Once the last approver signs off, the money moves.') }}">
                    @csrf
                    <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Approve') }}</button>
                </form>
                <form method="POST" action="{{ route('app.bank-transfers.reject', $transfer) }}" data-confirm="{{ __('Reject this transfer?') }}">
                    @csrf
                    <button type="submit" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Reject') }}</button>
                </form>
            @endif
        @else
            <form method="POST" action="{{ route('app.bank-transfers.destroy', $transfer) }}" data-confirm="{{ __('Permanently delete this transfer? This cannot be undone.') }}">
                @csrf @method('DELETE')
                <button type="submit" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Delete') }}</button>
            </form>
        @endif
        <a href="{{ route('app.bank-transfers.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('← Back') }}</a>
    </div>
</div>

<div class="max-w-2xl bg-white rounded-xl border border-slate-100 p-6">
    <div class="grid sm:grid-cols-2 gap-6">
        <div>
            <p class="text-xs font-semibold uppercase text-slate-500">{{ __('From account') }}</p>
            <p class="mt-1 font-medium text-slate-900">{{ $transfer->fromAccount->name }}</p>
        </div>
        <div>
            <p class="text-xs font-semibold uppercase text-slate-500">{{ __('To account') }}</p>
            <p class="mt-1 font-medium text-slate-900">{{ $transfer->toAccount->name }}</p>
        </div>
        <div>
            <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Amount') }}</p>
            <p class="mt-1 text-lg font-bold text-slate-900">{{ \App\Support\Money::format($transfer->amount) }}</p>
        </div>
        @if ((float) $transfer->fee_amount > 0)
            <div>
                <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Bank fee') }}</p>
                <p class="mt-1 text-lg font-bold text-slate-900">{{ \App\Support\Money::format($transfer->fee_amount) }}</p>
            </div>
        @endif
        <div>
            <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Project') }}</p>
            <p class="mt-1 font-medium text-slate-900">{{ $transfer->project?->name ?? '—' }}</p>
        </div>
        @if ($transfer->notes)
            <div class="sm:col-span-2">
                <p class="text-xs font-semibold uppercase text-slate-500">{{ __('Notes') }}</p>
                <p class="mt-1 text-slate-700">{{ $transfer->notes }}</p>
            </div>
        @endif
    </div>
</div>

@if ($transfer->receipts->isNotEmpty())
    <div class="max-w-2xl bg-white rounded-xl border border-slate-100 p-6 mt-6">
        <h3 class="font-semibold text-slate-900 mb-3">{{ __('Receipts on this deposit') }} ({{ $transfer->receipts->count() }})</h3>
        <ul class="divide-y divide-slate-50 text-sm">
            @foreach ($transfer->receipts as $link)
                <li class="flex items-center justify-between py-2">
                    <a href="{{ route('app.receipt-vouchers.show', $link->receiptVoucher) }}" class="text-brand-700 hover:underline">{{ $link->receiptVoucher->voucher_number }}</a>
                    <span class="text-slate-500">{{ \App\Support\Money::format($link->receiptVoucher->amount) }}</span>
                </li>
            @endforeach
        </ul>
    </div>
@endif

<div class="max-w-2xl bg-white rounded-xl border border-slate-100 p-6 mt-6">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <h3 class="font-semibold text-slate-900">{{ __('Attachments') }}</h3>
        <button type="button" onclick="document.getElementById('attach-file-input').click()" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Attach file') }}</button>
        <form method="POST" action="{{ route('app.bank-transfers.attachments.store', $transfer) }}" enctype="multipart/form-data" id="attach-file-form" class="hidden">
            @csrf
            <input type="file" name="file" id="attach-file-input" onchange="document.getElementById('attach-file-form').submit()">
        </form>
    </div>
    <p class="text-xs text-slate-400 mb-3">{{ __('Attach the proof for this movement — an ATM slip, a bank transfer confirmation, a photo of the cash count.') }}</p>

    @if ($transfer->attachments->isEmpty())
        <p class="text-sm text-slate-400">{{ __('No attachments') }}</p>
    @else
        <ul class="divide-y divide-slate-50">
            @foreach ($transfer->attachments as $attachment)
                <li class="flex items-center justify-between py-2 text-sm">
                    <a href="{{ Storage::url($attachment->path) }}" target="_blank" class="text-brand-700 hover:underline">{{ $attachment->original_name }}</a>
                    <div class="flex items-center gap-3 text-slate-400">
                        <span>{{ $attachment->humanSize() }}</span>
                        <form method="POST" action="{{ route('app.bank-transfers.attachments.destroy', [$transfer, $attachment]) }}" data-confirm="{{ __('Remove this attachment?') }}">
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
