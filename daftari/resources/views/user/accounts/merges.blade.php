@extends('layouts.app')

@section('title', __('Account merge history'))

@section('content')
@include('user.accounting.partials.tabs')

<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Account merge & retirement history') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Every merge and retirement is kept. A merge is undone only by a compensating journal entry.') }}</p>
    </div>
    <div class="flex items-center gap-2">
        <a href="{{ route('app.accounts.merge.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Merge accounts') }}</a>
        <a href="{{ route('app.accounts.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
    </div>
</div>

@if ($errors->any())
    <div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"><ul class="list-disc ps-4">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif

<div class="bg-white rounded-xl border border-slate-100">
    <table class="w-full text-sm">
        <thead><tr class="text-left text-slate-500 border-b border-slate-100">
            <th class="px-5 py-3 font-medium">{{ __('Date') }}</th>
            <th class="px-5 py-3 font-medium">{{ __('Type') }}</th>
            <th class="px-5 py-3 font-medium">{{ __('Accounts') }}</th>
            <th class="px-5 py-3 font-medium text-end">{{ __('Moved') }}</th>
            <th class="px-5 py-3 font-medium">{{ __('Journal') }}</th>
            <th class="px-5 py-3 font-medium">{{ __('Status') }}</th>
            <th class="px-5 py-3"></th>
        </tr></thead>
        <tbody>
        @forelse ($merges as $m)
            <tr class="border-b border-slate-50 align-top">
                <td class="px-5 py-3 whitespace-nowrap">{{ $m->merge_date->format('Y-m-d') }}</td>
                <td class="px-5 py-3">{{ $m->operation === 'merge' ? __('Merge') : __('Retire') }}</td>
                <td class="px-5 py-3">
                    {{ $m->sources->map(fn ($s) => $s->account?->code)->filter()->implode(', ') }}
                    @if ($m->target) → <span class="font-semibold">{{ $m->target->code }} {{ $m->target->name }}</span>@endif
                    @if ($m->reason)<p class="text-xs text-slate-400 mt-0.5">{{ $m->reason }}</p>@endif
                </td>
                <td class="px-5 py-3 text-end tabular-nums">{{ number_format($m->sources->sum(fn ($s) => (float) $s->net_balance), 2) }}</td>
                <td class="px-5 py-3">
                    @if ($m->journalEntry)<a href="{{ route('app.journals.show', $m->journalEntry) }}" class="text-brand-700 hover:underline">{{ $m->journalEntry->entry_number }}</a>@else — @endif
                    @if ($m->reversalJournalEntry)<br><a href="{{ route('app.journals.show', $m->reversalJournalEntry) }}" class="text-slate-500 hover:underline">{{ __('Reversal') }} {{ $m->reversalJournalEntry->entry_number }}</a>@endif
                </td>
                <td class="px-5 py-3">
                    <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold {{ $m->status === 'completed' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">{{ $m->status === 'completed' ? __('Completed') : __('Reversed') }}</span>
                </td>
                <td class="px-5 py-3 text-end">
                    @if ($m->operation === 'merge' && $m->isReversible())
                        <form method="POST" action="{{ route('app.accounts.merges.reverse', $m) }}" data-confirm="{{ __('Reverse this merge? A compensating journal entry is posted and the old accounts become active again.') }}" data-prompt-field="reason" data-prompt-label="{{ __('Reason for reversing') }}">
                            @csrf
                            <input type="hidden" name="reason" value="">
                            <button type="submit" class="text-red-600 hover:underline text-xs">{{ __('Reverse') }}</button>
                        </form>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="7" class="px-5 py-10 text-center text-slate-400">{{ __('No merges or retirements yet.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $merges->links() }}</div>
@endsection
