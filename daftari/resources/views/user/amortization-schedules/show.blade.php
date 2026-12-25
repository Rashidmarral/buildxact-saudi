@extends('layouts.app')

@section('title', $schedule->title)

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $schedule->title }}</h1>
        <p class="text-sm text-slate-500 mt-1">
            {{ $schedule->isPrepaid() ? __('Prepaid expense') : __('Deferred revenue') }} ·
            {{ $schedule->balanceAccount->code }} {{ $schedule->balanceAccount->name }} → {{ $schedule->targetAccount->code }} {{ $schedule->targetAccount->name }}
            @if ($schedule->overflowAccount)
                · {{ __('shortfall credited to') }} {{ $schedule->overflowAccount->code }} {{ $schedule->overflowAccount->name }}
            @endif
            ·
            {{ __(ucfirst($schedule->status)) }}
        </p>
    </div>
    <div class="flex items-center gap-2">
        @if ($schedule->status === 'active')
            <form method="POST" action="{{ route('app.amortization-schedules.post-due', $schedule) }}">@csrf
                <button class="rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Post due periods now') }}</button>
            </form>
            <form method="POST" action="{{ route('app.amortization-schedules.cancel', $schedule) }}" data-confirm="{{ __('Cancel this schedule? Periods already posted stay in the ledger; the remaining periods will never be posted.') }}">@csrf
                <button class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50">{{ __('Cancel schedule') }}</button>
            </form>
        @endif
        <a href="{{ route('app.amortization-schedules.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600">{{ __('Back') }}</a>
    </div>
</div>

@if (session('status'))<div class="mb-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif

<div class="grid sm:grid-cols-3 gap-4 mb-6">
    <div class="bg-white rounded-xl border border-slate-100 p-4"><p class="text-xs text-slate-500">{{ __('Total') }}</p><p class="text-lg font-semibold">{{ number_format((float) $schedule->total_amount, 2) }}</p></div>
    <div class="bg-white rounded-xl border border-slate-100 p-4"><p class="text-xs text-slate-500">{{ __('Recognised') }}</p><p class="text-lg font-semibold">{{ number_format($schedule->postedAmount(), 2) }}</p></div>
    <div class="bg-white rounded-xl border border-slate-100 p-4"><p class="text-xs text-slate-500">{{ __('Remaining') }}</p><p class="text-lg font-semibold">{{ number_format($schedule->remainingAmount(), 2) }}</p></div>
</div>

<div class="bg-white rounded-xl border border-slate-100">
    <table class="w-full text-sm">
        <thead><tr class="text-left text-slate-500 border-b border-slate-100">
            <th class="px-6 py-3 font-medium">#</th><th class="px-6 py-3 font-medium">{{ __('Date') }}</th>
            <th class="px-6 py-3 font-medium text-end">{{ __('Amount') }}</th><th class="px-6 py-3 font-medium">{{ __('Status') }}</th>
        </tr></thead>
        <tbody>
            @foreach ($schedule->entries as $entry)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-6 py-3">{{ $entry->period_no }}</td>
                    <td class="px-6 py-3">{{ $entry->period_date->format('Y-m-d') }}</td>
                    <td class="px-6 py-3 text-end">
                        {{ number_format((float) $entry->amount, 2) }}
                        @if ((float) $entry->overflow_amount > 0 && $schedule->overflowAccount)
                            <span class="block text-xs text-slate-400">{{ __(':prepaid from :prepaid_account, :accrued to :accrued_account', [
                                'prepaid' => number_format((float) $entry->amount - (float) $entry->overflow_amount, 2), 'prepaid_account' => $schedule->balanceAccount->name,
                                'accrued' => number_format((float) $entry->overflow_amount, 2), 'accrued_account' => $schedule->overflowAccount->name,
                            ]) }}</span>
                        @endif
                    </td>
                    <td class="px-6 py-3">
                        @if ($entry->posted_at && $entry->journalEntry)
                            <a class="text-brand-700 hover:underline" href="{{ route('app.journals.show', $entry->journalEntry) }}">{{ __('Posted') }} · {{ $entry->journalEntry->entry_number }}</a>
                        @elseif ($entry->posted_at) {{ __('Posted') }}
                        @else <span class="text-slate-400">{{ __('Scheduled') }}</span> @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endsection
