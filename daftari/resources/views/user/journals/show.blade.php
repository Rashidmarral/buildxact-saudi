@extends('layouts.app')

@section('title', $journalEntry->entry_number)

@section('content')
@include('user.accounting.partials.tabs')

<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ $journalEntry->entry_number }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ $journalEntry->description }}</p>
        @if ($journalEntry->auto_reverse_on)
            <p class="text-sm mt-1 {{ $journalEntry->auto_reversed_at ? 'text-slate-400' : 'text-amber-700' }}">
                {{ $journalEntry->auto_reversed_at
                    ? __('Auto-reversed (scheduled for :date).', ['date' => $journalEntry->auto_reverse_on->format('Y-m-d')])
                    : __('Scheduled to auto-reverse on :date.', ['date' => $journalEntry->auto_reverse_on->format('Y-m-d')]) }}
            </p>
        @endif
        @if ($journalEntry->source_type !== 'manual')
            {{--
                Posted entries are never edited or deleted directly — that
                would destroy the audit trail a double-entry ledger exists
                to preserve. A document-generated entry is corrected by
                voiding or editing the document that created it instead,
                which reverses or re-posts this entry automatically.
            --}}
            <p class="text-sm text-slate-400 mt-1">{{ __('Generated automatically — to correct a mistake, fix or void the record that created it rather than editing this entry.') }}</p>
        @endif
    </div>
    <div class="flex items-center gap-2">
        @if ($journalEntry->source_type === 'manual')
            @if (! $alreadyReversed)
                {{--
                    "no way to record *why* it's being reversed" — a
                    permanent, money-moving action gets its real amount in
                    the confirmation text, not a generic message, and an optional
                    reason captured into the reversal's own description and
                    the audit log, rather than a bare one-click button.
                --}}
                <details class="relative">
                    <summary class="list-none cursor-pointer select-none rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Reverse') }}</summary>
                    <form method="POST" action="{{ route('app.journals.reverse', $journalEntry) }}"
                        data-confirm="{{ __('Post a reversing entry for :amount? This cannot be undone.', ['amount' => \App\Support\Money::format($journalEntry->lines->sum('debit'))]) }}"
                        class="absolute right-0 z-10 mt-2 w-72 rounded-lg border border-slate-200 bg-white p-4 shadow-lg space-y-2">
                        @csrf
                        <label class="block text-xs font-medium text-slate-500">{{ __('Reason (optional)') }}</label>
                        <textarea name="reason" rows="2" class="w-full rounded-lg border border-slate-200 text-sm" placeholder="{{ __('e.g. Miscoded to the wrong account') }}"></textarea>
                        <button type="submit" class="w-full rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">{{ __('Confirm reversal') }}</button>
                    </form>
                </details>
            @else
                <span class="rounded-lg bg-slate-100 px-4 py-2 text-sm font-semibold text-slate-500">{{ __('Reversed') }}</span>
            @endif
        @elseif ($sourceDocumentLink = $journalEntry->sourceDocumentLink())
            <a href="{{ $sourceDocumentLink['url'] }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Open :label', ['label' => $sourceDocumentLink['label']]) }}</a>
        @endif
        <a href="{{ route('app.journals.manual.create', ['duplicate_of' => $journalEntry->id]) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Duplicate') }}</a>
        <a href="{{ route('app.journals.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back to journals') }}</a>
    </div>
</div>

<div class="bg-white rounded-xl border border-slate-100 p-6 mb-6 grid sm:grid-cols-3 gap-4 text-sm">
    <div><p class="text-xs text-slate-400">{{ __('Date') }}</p><p class="font-semibold text-slate-800">{{ $journalEntry->entry_date->format('Y-m-d') }}</p></div>
    <div><p class="text-xs text-slate-400">{{ __('Source') }}</p><p class="font-semibold text-slate-800">{{ ucfirst(str_replace('_', ' ', $journalEntry->source_type ?? '—')) }} @if($journalEntry->source_id) #{{ $journalEntry->source_id }} @endif</p></div>
    <div><p class="text-xs text-slate-400">{{ __('Recorded by') }}</p><p class="font-semibold text-slate-800">{{ $journalEntry->creator->name ?? __('System') }}</p></div>
</div>

<div class="bg-white rounded-xl border border-slate-100">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-slate-500 border-b border-slate-100">
                <th class="px-5 py-3 font-medium">{{ __('Account') }}</th>
                <th class="px-5 py-3 font-medium">{{ __('Memo') }}</th>
                <th class="px-5 py-3 font-medium text-end">{{ __('Debit') }}</th>
                <th class="px-5 py-3 font-medium text-end">{{ __('Credit') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($journalEntry->lines as $line)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-5 py-3 font-medium text-slate-800">{{ $line->account->label() }}</td>
                    <td class="px-5 py-3 text-slate-500">{{ $line->memo ?: ($line->costCenter->name ?? '—') }}</td>
                    <td class="px-5 py-3 text-end">{{ $line->debit > 0 ? number_format($line->debit, 2) : '' }}</td>
                    <td class="px-5 py-3 text-end">{{ $line->credit > 0 ? number_format($line->credit, 2) : '' }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="border-t border-slate-200 font-semibold text-slate-900">
                <td class="px-5 py-3" colspan="2">{{ __('Total') }}</td>
                <td class="px-5 py-3 text-end">{{ number_format($journalEntry->totalDebit(), 2) }}</td>
                <td class="px-5 py-3 text-end">{{ number_format($journalEntry->totalCredit(), 2) }}</td>
            </tr>
        </tfoot>
    </table>
</div>

<div class="max-w-2xl bg-white rounded-xl border border-slate-100 p-6 mt-6">
    <h3 class="font-semibold text-slate-900 mb-3">{{ __('Attachments') }}</h3>
    <form method="POST" action="{{ route('app.journals.attachments.store', $journalEntry) }}" enctype="multipart/form-data" class="mb-4">
        @csrf
        <input type="file" name="file" required class="text-sm">
        <button type="submit" class="ms-2 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Upload') }}</button>
    </form>
    <p class="text-xs text-slate-400 mb-3">{{ __('Supporting evidence for this entry — a bank notice, a correction memo, a backing calculation — kept for your year-end audit.') }}</p>
    @forelse ($journalEntry->attachments as $attachment)
        <div class="flex items-center justify-between py-2 border-b border-slate-50 last:border-0">
            <a href="{{ \Illuminate\Support\Facades\Storage::url($attachment->path) }}" target="_blank" class="text-sm text-brand-700 hover:underline">{{ $attachment->original_name }}</a>
            <span class="flex items-center gap-3">
                <span class="text-xs text-slate-400">{{ $attachment->humanSize() }}</span>
                <form method="POST" action="{{ route('app.journals.attachments.destroy', [$journalEntry, $attachment]) }}" data-confirm="{{ __('Remove this attachment?') }}">
                    @csrf @method('DELETE')
                    <button type="submit" class="text-xs text-red-600 hover:underline">{{ __('Remove') }}</button>
                </form>
            </span>
        </div>
    @empty
        <p class="text-sm text-slate-400">{{ __('No attachments yet.') }}</p>
    @endforelse
</div>
@endsection
