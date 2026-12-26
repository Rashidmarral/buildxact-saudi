@extends('layouts.app')

@section('title', __('Gift card :code', ['code' => $card->code]))

@section('content')
<div class="mb-6 flex flex-wrap items-center justify-between gap-3">
    <div>
        <p class="text-xs uppercase text-slate-500">{{ __('Gift card') }}</p>
        <h1 class="font-mono text-3xl font-bold tracking-wide text-slate-900">{{ $card->code }}</h1>
    </div>
    @if ($card->status !== 'void' && ! $card->redemptions->whereNull('reverted_at')->count() && (float) $card->balance >= (float) $card->initial_amount)
        <form method="POST" action="{{ route('app.gift-cards.void', $card) }}" data-confirm="{{ __('Cancel this gift card and reverse its sale?') }}">@csrf
            <button class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-600 hover:bg-red-50">{{ __('Cancel card') }}</button>
        </form>
    @endif
</div>

@if ($errors->any())
    <div class="mb-4 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">@foreach ($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>
@endif

<div class="grid gap-4 sm:grid-cols-3 mb-6">
    <div class="rounded-xl border border-slate-100 bg-white p-5"><p class="text-xs text-slate-500">{{ __('Value') }}</p><p class="text-xl font-semibold">{{ \App\Support\Money::format($card->initial_amount) }}</p></div>
    <div class="rounded-xl border border-slate-100 bg-white p-5"><p class="text-xs text-slate-500">{{ __('Balance') }}</p><p class="text-xl font-semibold">{{ \App\Support\Money::format($card->balance) }}</p></div>
    <div class="rounded-xl border border-slate-100 bg-white p-5"><p class="text-xs text-slate-500">{{ __('Status') }}</p><p class="text-xl font-semibold">{{ $card->isExpired() && $card->status === 'active' ? __('Expired') : __(ucfirst($card->status)) }}</p>
        <p class="text-xs text-slate-400">{{ $card->expires_at ? __('Expires :date', ['date' => $card->expires_at->format('d M Y')]) : __('No expiry') }}</p></div>
</div>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    <table class="w-full text-sm">
        <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="px-6 py-3 text-start">{{ __('Date') }}</th><th class="px-6 py-3 text-start">{{ __('Sale') }}</th><th class="px-6 py-3 text-end">{{ __('Amount') }}</th></tr></thead>
        <tbody>
        @forelse ($card->redemptions as $r)
            <tr class="border-t border-slate-50 {{ $r->reverted_at ? 'text-slate-400 line-through' : '' }}">
                <td class="px-6 py-3">{{ $r->created_at->format('d M Y H:i') }}</td>
                <td class="px-6 py-3">{{ $r->sale?->sale_number ?? '—' }}@if ($r->reverted_at) <span class="no-underline">({{ __('sale voided') }})</span>@endif</td>
                <td class="px-6 py-3 text-end">{{ \App\Support\Money::format($r->amount) }}</td>
            </tr>
        @empty
            <tr><td colspan="3" class="px-6 py-8 text-center text-slate-400">{{ __('Not used yet.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
