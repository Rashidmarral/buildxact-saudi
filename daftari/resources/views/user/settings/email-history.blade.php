@extends('layouts.app')

@section('title', __('Email history'))

@section('content')
<div class="max-w-5xl">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold text-slate-900">{{ __('Email history') }}</h2>
            <p class="text-sm text-slate-500 mt-1">{{ __('Emails your company sent through Daftari in the last 180 days. "Sent" means the mail server accepted it — it can\'t tell you whether it was delivered or opened.') }}</p>
        </div>
        <form method="GET" class="flex items-center gap-2">
            <input type="search" name="q" value="{{ $q }}" placeholder="{{ __('Search recipient or subject') }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Search') }}</button>
        </form>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 overflow-hidden">
        @if ($logs->isEmpty())
            <p class="px-6 py-10 text-sm text-slate-500 text-center">{{ __('No emails recorded yet.') }}</p>
        @else
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-slate-500 border-b border-slate-100 bg-slate-50/60">
                        <th class="py-3 px-5 font-medium text-start">{{ __('Sent') }}</th>
                        <th class="py-3 px-5 font-medium text-start">{{ __('To') }}</th>
                        <th class="py-3 px-5 font-medium text-start">{{ __('Subject') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($logs as $log)
                        <tr class="border-b border-slate-50 last:border-0">
                            <td class="py-3 px-5 text-slate-500 whitespace-nowrap">{{ $log->sent_at->format('Y-m-d H:i') }}</td>
                            <td class="py-3 px-5 text-slate-900">{{ $log->to_address }}</td>
                            <td class="py-3 px-5 text-slate-600">{{ $log->subject }} @if ($log->has_attachment)<span class="ms-1 text-xs text-slate-400">&#128206;</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
    <div class="mt-4">{{ $logs->links() }}</div>
</div>
@endsection
