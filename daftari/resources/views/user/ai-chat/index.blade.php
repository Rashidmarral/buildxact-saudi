@extends('layouts.app')

@section('title', __('AI Chat Assistant'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('AI Chat Assistant') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Ask about your trial balance, balance sheet, VAT position, or a specific invoice or bill — the assistant can only read your own company\'s data.') }}</p>
    </div>
    <form method="POST" action="{{ route('app.ai-chat.create') }}">
        @csrf
        <button type="submit" class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('New conversation') }}</button>
    </form>
</div>

@if (session('status'))
    <div class="mb-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
@endif

<div class="bg-white rounded-xl border border-slate-100 overflow-hidden">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-slate-500 border-b border-slate-100 bg-slate-50/60">
                <th class="px-5 py-3 font-medium">{{ __('Conversation') }}</th>
                <th class="px-5 py-3 font-medium">{{ __('Last message') }}</th>
                <th class="px-5 py-3"></th>
            </tr>
        </thead>
        <tbody>
            @forelse ($conversations as $conversation)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-5 py-3 font-medium text-slate-800">{{ $conversation->title ?? __('New conversation') }}</td>
                    <td class="px-5 py-3 text-slate-500">{{ $conversation->last_message_at?->diffForHumans() ?? '—' }}</td>
                    <td class="px-5 py-3 text-end"><a href="{{ route('app.ai-chat.show', $conversation) }}" class="text-brand-700 hover:underline">{{ __('Open') }}</a></td>
                </tr>
            @empty
                <tr><td colspan="3" class="px-5 py-8 text-center text-slate-400">{{ __('No conversations yet.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
