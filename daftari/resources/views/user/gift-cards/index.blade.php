@extends('layouts.app')

@section('title', __('Gift cards'))

@section('content')
<div class="mb-6 flex flex-wrap items-center justify-between gap-3">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('Gift cards') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Unredeemed balance on active cards:') }} <span class="font-semibold text-slate-800">{{ \App\Support\Money::format($outstanding) }}</span></p>
    </div>
    <a href="{{ route('app.gift-cards.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Sell a gift card') }}</a>
</div>

@if ($errors->any())
    <div class="mb-4 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">@foreach ($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>
@endif

<form method="GET" class="mb-4"><input type="search" name="search" value="{{ $search }}" placeholder="{{ __('Search code or holder') }}" class="w-full max-w-sm rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></form>

<div class="bg-white rounded-xl border border-slate-100 overflow-x-auto">
    <table class="w-full text-sm">
        <thead class="bg-slate-50 text-start text-xs uppercase text-slate-500"><tr>
            <th class="px-6 py-3 text-start">{{ __('Code') }}</th><th class="px-6 py-3 text-start">{{ __('Holder') }}</th>
            <th class="px-6 py-3 text-end">{{ __('Value') }}</th><th class="px-6 py-3 text-end">{{ __('Balance') }}</th>
            <th class="px-6 py-3 text-start">{{ __('Expires') }}</th><th class="px-6 py-3 text-start">{{ __('Status') }}</th>
        </tr></thead>
        <tbody>
        @forelse ($cards as $card)
            <tr class="border-t border-slate-50">
                <td class="px-6 py-3 font-mono font-medium"><a href="{{ route('app.gift-cards.show', $card) }}" class="text-brand-700 hover:underline">{{ $card->code }}</a></td>
                <td class="px-6 py-3 text-slate-600">{{ $card->holder_name ?: '—' }}</td>
                <td class="px-6 py-3 text-end">{{ \App\Support\Money::format($card->initial_amount) }}</td>
                <td class="px-6 py-3 text-end font-semibold">{{ \App\Support\Money::format($card->balance) }}</td>
                <td class="px-6 py-3 text-slate-600">{{ $card->expires_at?->format('d M Y') ?? '—' }}</td>
                <td class="px-6 py-3">{{ $card->isExpired() && $card->status === 'active' ? __('Expired') : __(ucfirst($card->status)) }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="px-6 py-10 text-center text-slate-400">{{ __('No gift cards sold yet.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $cards->links() }}</div>
@endsection
