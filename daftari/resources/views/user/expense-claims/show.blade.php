@extends('layouts.app')

@section('title', $claim->claim_number)

@section('content')
@php
    $badge = match ($claim->status) {
        'submitted' => ['bg-amber-50 text-amber-700', __('Awaiting approval')],
        'approved' => ['bg-emerald-50 text-emerald-700', $claim->isPaid() ? __('Paid back') : __('Approved - awaiting payment')],
        'rejected' => ['bg-red-50 text-red-600', __('Rejected')],
        default => ['bg-slate-100 text-slate-500', __('Draft')],
    };
    $isOwn = $claim->submitted_by === auth()->id();
@endphp
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $claim->claim_number }} &middot; {{ $claim->title }}
            <span class="ms-2 rounded-full px-2.5 py-0.5 align-middle text-xs font-semibold {{ $badge[0] }}">{{ $badge[1] }}</span></h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Claimed by :name', ['name' => $claim->submitter?->name]) }} &middot; {{ \App\Support\Money::format($claim->total) }}@if ((float) $claim->advance_amount > 0) &middot; {{ __('Advance deducted: :amount', ['amount' => \App\Support\Money::format($claim->advance_amount)]) }} &middot; <strong>{{ __('To pay back: :amount', ['amount' => \App\Support\Money::format((float) $claim->total - (float) $claim->advance_amount)]) }}</strong>@endif</p>
    </div>
    <div class="flex flex-wrap gap-2">
        <a href="{{ route('app.expense-claims.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('All claims') }}</a>
        @if ($isOwn && $claim->isEditable())
            <a href="{{ route('app.expense-claims.edit', $claim) }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Edit') }}</a>
            <form method="POST" action="{{ route('app.expense-claims.submit', $claim) }}">@csrf<button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Submit for approval') }}</button></form>
            <form method="POST" action="{{ route('app.expense-claims.destroy', $claim) }}" data-confirm="{{ __('Delete this claim?') }}">@csrf @method('DELETE')<button class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Delete') }}</button></form>
        @endif
        @if ($canApprove)
            <form method="POST" action="{{ route('app.expense-claims.approve', $claim) }}" data-confirm="{{ __('Approve this claim? The expenses will be booked and owed back to the claimant.') }}" class="flex items-center gap-2">@csrf
                <input type="number" step="0.01" min="0" max="{{ $claim->total }}" name="advance_amount" placeholder="{{ __('Advance already paid') }}" title="{{ __('Cash the claimant was already given up front — it is deducted from what is paid back.') }}" class="w-40 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"><button class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">{{ __('Approve') }}</button></form>
        @endif
    </div>
</div>

@if (session('status'))<div class="mb-6 rounded-xl border border-emerald-100 bg-emerald-50 p-4 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-6 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
@if ($claim->status === 'rejected' && $claim->rejection_reason)
    <div class="mb-6 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700"><strong>{{ __('Rejected') }}:</strong> {{ $claim->rejection_reason }}@if ($isOwn) &middot; {{ __('Edit the claim and submit it again.') }}@endif</div>
@endif

<div class="bg-white rounded-xl border border-slate-100 p-6 mb-6">
    @if ($claim->notes)<p class="text-sm text-slate-600 mb-4">{{ $claim->notes }}</p>@endif
    <table class="w-full text-sm">
        <thead>
            <tr class="text-slate-500 border-b border-slate-100">
                <th class="py-2 font-medium text-start">{{ __('Date') }}</th>
                <th class="py-2 font-medium text-start">{{ __('Description') }}</th>
                <th class="py-2 font-medium text-start">{{ __('Category') }}</th>
                <th class="py-2 font-medium text-end">{{ __('Amount') }}</th>
                @if ($claim->status === 'approved')<th class="py-2 font-medium text-start ps-4">{{ __('Payment') }}</th>@endif
            </tr>
        </thead>
        <tbody>
            @foreach ($claim->items as $item)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="py-2">{{ $item->expense_date->format('Y-m-d') }}</td>
                    <td class="py-2">{{ $item->description }}@if ($item->allowanceNote())<span class="text-slate-400"> &middot; {{ $item->allowanceNote() }}</span>@endif @if ($item->vendor_name)<span class="text-slate-400"> &middot; {{ $item->vendor_name }}</span>@endif</td>
                    <td class="py-2 text-slate-500">{{ $item->category?->name ?: '—' }}</td>
                    <td class="py-2 text-end">{{ \App\Support\Money::format($item->gross_amount) }}</td>
                    @if ($claim->status === 'approved')
                        <td class="py-2 ps-4">
                            @if ($item->expense?->isSettled())
                                <span class="text-emerald-700">{{ __('Paid') }}</span>
                            @elseif ($item->expense && auth()->user()->hasPermission('cash_banks'))
                                <a href="{{ route('app.payment-vouchers.create', ['expense_id' => $item->expense_id]) }}" class="text-brand-700 hover:underline">{{ __('Pay back') }}</a>
                            @else
                                <span class="text-slate-400">{{ __('Awaiting payment') }}</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

@if ($canApprove)
    <div class="bg-white rounded-xl border border-slate-100 p-6 mb-6">
        <h3 class="font-semibold text-slate-900 mb-3">{{ __('Reject this claim') }}</h3>
        <form method="POST" action="{{ route('app.expense-claims.reject', $claim) }}" class="flex flex-wrap gap-3">
            @csrf
            <input type="text" name="rejection_reason" required maxlength="1000" placeholder="{{ __('Reason') }}" class="flex-1 min-w-[16rem] rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            <button class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Reject') }}</button>
        </form>
    </div>
@endif

<div class="bg-white rounded-xl border border-slate-100 p-6">
    <h3 class="font-semibold text-slate-900 mb-3">{{ __('Receipts') }}</h3>
    <ul class="divide-y divide-slate-50 mb-4">
        @forelse ($claim->attachments as $file)
            <li class="flex items-center justify-between py-2 text-sm">
                <a href="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($file->path) }}" target="_blank" rel="noopener" class="text-brand-700 hover:underline">{{ $file->original_name }}</a>
                @if ($isOwn && ($claim->isEditable() || $claim->status === 'submitted'))
                    <form method="POST" action="{{ route('app.expense-claims.attachments.destroy', [$claim, $file]) }}" data-confirm="{{ __('Remove this receipt?') }}">@csrf @method('DELETE')<button class="text-xs text-red-600 hover:underline">{{ __('Remove') }}</button></form>
                @endif
            </li>
        @empty
            <li class="py-2 text-sm text-slate-400">{{ __('No receipts attached.') }}</li>
        @endforelse
    </ul>
    @if ($isOwn && ($claim->isEditable() || $claim->status === 'submitted'))
        <form method="POST" action="{{ route('app.expense-claims.attachments.store', $claim) }}" enctype="multipart/form-data" class="flex items-center gap-3">
            @csrf
            <input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp" required class="flex-1 text-sm">
            <button class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Attach receipt') }}</button>
        </form>
    @endif
</div>
@endsection
