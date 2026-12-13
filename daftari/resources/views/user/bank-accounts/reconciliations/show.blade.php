@extends('layouts.app')

@section('title', __('Reconciliation'))

@section('content')
@php
    $isDone = $reconciliation->status === 'completed';
@endphp

<div class="flex items-start justify-between mb-6">
    <div>
        <h1 class="text-lg font-semibold text-slate-900">{{ __('Reconcile :account', ['account' => $reconciliation->bankAccount->name]) }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Statement date :date, ending balance :balance', ['date' => $reconciliation->statement_date->format('Y-m-d'), 'balance' => \App\Support\Money::format($reconciliation->statement_ending_balance)]) }}</p>
    </div>
    <a href="{{ route('app.bank-reconciliations.index', $reconciliation->bank_account_id) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
</div>

@if (session('status'))
    <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>
@endif
@if (session('import_errors') && count(session('import_errors')))
    <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700">
        <p class="font-semibold mb-1">{{ __('Some rows were skipped:') }}</p>
        <ul class="list-disc ps-4 space-y-1">
            @foreach (session('import_errors') as $err)<li>{{ $err }}</li>@endforeach
        </ul>
    </div>
@endif

@if ($isDone)
    <div class="mb-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700 flex items-center justify-between flex-wrap gap-3">
        <span>{{ __('This reconciliation is completed.') }}</span>
        <form method="POST" action="{{ route('app.bank-reconciliations.reopen', $reconciliation) }}" data-confirm="{{ __('Reopen this reconciliation for further matching?') }}">
            @csrf
            <button type="submit" class="rounded-lg border border-emerald-300 px-4 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-100">{{ __('Reopen') }}</button>
        </form>
    </div>
@elseif ($unmatchedCount === 0 && $candidates->isEmpty())
    <div class="mb-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700 flex items-center justify-between">
        <span>{{ __('Everything is matched — ready to complete.') }}</span>
        <form method="POST" action="{{ route('app.bank-reconciliations.complete', $reconciliation) }}">
            @csrf
            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Mark reconciliation complete') }}</button>
        </form>
    </div>
@else
    <div class="mb-6 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700 flex items-center justify-between flex-wrap gap-3">
        <span>{{ __(':unmatched statement line(s) and :outstanding book transaction(s) still need matching.', ['unmatched' => $unmatchedCount, 'outstanding' => $candidates->count()]) }}</span>
        <form method="POST" action="{{ route('app.bank-reconciliations.complete', $reconciliation) }}" data-confirm="{{ __('Complete this reconciliation with unmatched items remaining?') }}">
            @csrf
            <button type="submit" class="rounded-lg border border-amber-300 px-4 py-2 text-sm font-semibold text-amber-800 hover:bg-amber-100">{{ __('Complete anyway') }}</button>
        </form>
    </div>
@endif

@unless ($isDone)
    <div class="mb-4 flex flex-wrap items-center gap-3 text-sm">
        <form method="POST" action="{{ route('app.bank-reconciliations.apply-rules', $reconciliation) }}">@csrf
            <button class="rounded-lg border border-slate-200 bg-white px-4 py-2 font-semibold text-slate-700 hover:border-slate-300">{{ __('Apply bank rules') }}</button>
        </form>
        <a href="{{ route('app.bank-rules.index') }}" class="text-brand-700 hover:underline">{{ __('Manage bank rules') }}</a>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-6 mb-6">
        <h2 class="font-semibold text-slate-900 mb-1">{{ __('Import statement') }}</h2>
        <p class="text-xs text-slate-500 mb-1">{{ __('CSV with columns: date, description, reference (optional), amount. Positive amounts are deposits, negative are withdrawals.') }}</p>
        <p class="text-xs text-slate-500 mb-1">{{ __('Excel (.xlsx/.xls) statements are read from the first sheet: a header row with a Date column and either an Amount column or separate Debit and Credit columns (English or Arabic headings). SWIFT MT940 (.sta/.mt940) and OFX/QFX files are also accepted.') }}</p>
        <p class="text-xs text-slate-500 mb-4">{{ __('PDF statements are also accepted — read on a best-effort basis since every bank lays its statement out differently. Review the imported lines below and remove anything that came out wrong. Re-importing the same statement skips any line already on file here, so it is always safe to import again.') }}</p>
        <form method="POST" action="{{ route('app.bank-reconciliations.import', $reconciliation) }}" enctype="multipart/form-data" class="flex items-center gap-3">
            @csrf
            <input type="file" name="file" accept=".csv,.txt,.pdf,.xlsx,.xls,.sta,.mt940,.ofx,.qfx" required class="flex-1 text-sm">
            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700 whitespace-nowrap">{{ __('Import lines') }}</button>
        </form>
    </div>
@endunless

@unless ($isDone)
    <form id="bulk-remove-form" method="POST" action="{{ route('app.bank-reconciliations.destroy-lines', $reconciliation) }}" data-confirm="{{ __('Remove the selected statement lines?') }}">
        @csrf
        @method('DELETE')
    </form>
@endunless

<div class="grid lg:grid-cols-2 gap-6">
    <div class="bg-white rounded-xl border border-slate-100">
        <div class="px-5 py-3 border-b border-slate-100 flex items-center justify-between gap-3 flex-wrap">
            <div class="flex items-center gap-3">
                <span class="font-semibold text-slate-900 text-sm">{{ __('Statement lines') }}</span>
                @unless ($isDone)
                    <button type="submit" form="bulk-remove-form" id="bulk-remove-button" disabled
                        class="rounded-lg border border-red-200 px-3 py-1 text-xs font-semibold text-red-600 hover:bg-red-50 disabled:opacity-40 disabled:cursor-not-allowed disabled:hover:bg-transparent">
                        {{ __('Remove selected') }}
                    </button>
                @endunless
            </div>
            <form method="GET" class="flex items-center gap-2 text-xs font-normal text-slate-500">
                <label for="per_page">{{ __('Show') }}</label>
                <select id="per_page" name="per_page" onchange="this.form.submit()" class="rounded-lg border border-slate-200 text-xs py-1 focus:border-brand-500 focus:ring-brand-500">
                    @foreach ([15, 25, 50, 100] as $option)
                        <option value="{{ $option }}" @selected($perPage === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <span>{{ __('per page') }}</span>
            </form>
        </div>
        <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100 bg-slate-50/60">
                    @unless ($isDone)
                        <th class="px-4 py-2 w-8">
                            <input type="checkbox" id="select-all-lines" class="rounded border-slate-300" aria-label="{{ __('Select all') }}">
                        </th>
                    @endunless
                    <th class="px-3 py-2 font-medium">{{ __('Date') }}</th>
                    <th class="px-3 py-2 font-medium">{{ __('Description') }}</th>
                    <th class="px-3 py-2 font-medium text-end">{{ __('Amount') }}</th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($lines as $line)
                    <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50/60">
                        @unless ($isDone)
                            <td class="px-4 py-2">
                                <input type="checkbox" name="line_ids[]" value="{{ $line->id }}" form="bulk-remove-form" class="line-checkbox rounded border-slate-300">
                            </td>
                        @endunless
                        <td class="px-3 py-2 text-slate-500 whitespace-nowrap">{{ $line->date->format('Y-m-d') }}</td>
                        <td class="px-3 py-2">{{ $line->description }}</td>
                        <td class="px-3 py-2 text-end font-medium whitespace-nowrap {{ $line->amount >= 0 ? 'text-emerald-600' : 'text-red-600' }}">{{ \App\Support\Money::format($line->amount) }}</td>
                        <td class="px-3 py-2 text-end">
                            @if ($line->isMatched())
                                <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">{{ __('Matched') }}</span>
                                @unless ($isDone)
                                    <form method="POST" action="{{ route('app.bank-statement-lines.unmatch', $line) }}" class="inline">
                                        @csrf
                                        <button type="submit" class="text-xs text-slate-400 hover:text-red-600 ms-2">{{ __('Undo') }}</button>
                                    </form>
                                @endunless
                            @elseif (! $isDone)
                                <div class="flex flex-col items-end gap-1">
                                    <a href="{{ route('app.bank-statement-lines.split', $line) }}" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('Split / post to accounts') }}</a>
                                    <form method="POST" action="{{ route('app.bank-statement-lines.match', $line) }}" class="inline-flex flex-wrap items-center justify-end gap-1 max-w-[180px]">
                                        @csrf
                                        <select name="matched_id_composite" onchange="this.form.matched_type.value=this.value.split(':')[0]; this.form.matched_id.value=this.value.split(':')[1];" class="w-full max-w-[160px] rounded-lg border border-slate-200 text-xs focus:border-brand-500 focus:ring-brand-500">
                                            <option value="">{{ __('Match to…') }}</option>
                                            {{--
                                                "that 1 halala difference is coming with my bank sheet" — exact
                                                amount only used to hide a candidate that's just a hair off
                                                (a rounding difference, a small bank fee) from this list
                                                entirely, leaving no way to match it manually either. Within
                                                1 of this line's amount still shows, closest first, so a
                                                near-exact match is still easy to find without flooding the
                                                list with unrelated amounts.
                                            --}}
                                            @foreach ($candidates->filter(fn ($c) => abs($c['amount'] - (float) $line->amount) < 1.00)->sortBy(fn ($c) => abs($c['amount'] - (float) $line->amount)) as $c)
                                                <option value="{{ $c['type'] }}:{{ $c['id'] }}">{{ $c['label'] }}{{ abs($c['amount'] - (float) $line->amount) > 0.004 ? ' ('.\App\Support\Money::format($c['amount']).')' : '' }}</option>
                                            @endforeach
                                        </select>
                                        <input type="hidden" name="matched_type" value="">
                                        <input type="hidden" name="matched_id" value="">
                                        <button type="submit" class="text-xs text-brand-700 hover:underline">{{ __('Match') }}</button>
                                    </form>
                                    {{--
                                        "we can not directly import or add those transaction directly to
                                        our system if that transaction is not registered in our system" —
                                        when nothing in "Outstanding book transactions" is a fit because
                                        the real transaction was simply never recorded yet, this sends the
                                        user to actually register it (a real Expense/Income, fully subject
                                        to the normal approval/VAT rules) instead of inventing a shortcut
                                        that would post straight to the ledger from here. amount's sign
                                        decides which of the two it must be — a bank statement line is
                                        never ambiguous about money in vs. money out.
                                    --}}
                                    <a href="{{ $line->amount < 0
                                            ? route('app.expenses.create', ['bank_account_id' => $reconciliation->bank_account_id, 'reconciliation_id' => $reconciliation->id, 'bank_statement_line_id' => $line->id, 'date' => $line->date->format('Y-m-d'), 'amount' => $line->amount, 'description' => $line->description])
                                            : route('app.incomes.create', ['bank_account_id' => $reconciliation->bank_account_id, 'reconciliation_id' => $reconciliation->id, 'bank_statement_line_id' => $line->id, 'date' => $line->date->format('Y-m-d'), 'amount' => $line->amount, 'description' => $line->description]) }}"
                                        class="text-xs text-slate-500 hover:text-brand-700 hover:underline">
                                        {{ __('+ Record new transaction') }}
                                    </a>
                                </div>
                            @else
                                <span class="text-xs text-slate-400">{{ __('Unmatched') }}</span>
                            @endif
                            @unless ($isDone)
                                <form method="POST" action="{{ route('app.bank-statement-lines.destroy', $line) }}" class="inline" data-confirm="{{ __('Remove this imported line?') }}">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="text-xs text-slate-400 hover:text-red-600 ms-2">{{ __('Remove') }}</button>
                                </form>
                            @endunless
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $isDone ? 4 : 5 }}" class="px-5 py-8 text-center text-slate-400">{{ __('No statement lines imported yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
        @if ($lines->hasPages())
            <div class="px-5 py-3 border-t border-slate-100">{{ $lines->links() }}</div>
        @endif
    </div>

    <div class="bg-white rounded-xl border border-slate-100">
        <div class="px-5 py-3 border-b border-slate-100 font-semibold text-slate-900 text-sm">{{ __('Outstanding book transactions') }}</div>
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100 bg-slate-50/60">
                    <th class="px-5 py-2 font-medium">{{ __('Date') }}</th>
                    <th class="px-5 py-2 font-medium">{{ __('Description') }}</th>
                    <th class="px-5 py-2 font-medium text-end">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($candidates as $c)
                    <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50/60">
                        <td class="px-5 py-2 text-slate-500 whitespace-nowrap">{{ $c['date']->format('Y-m-d') }}</td>
                        <td class="px-5 py-2">{{ $c['label'] }}</td>
                        <td class="px-5 py-2 text-end font-medium whitespace-nowrap {{ $c['amount'] >= 0 ? 'text-emerald-600' : 'text-red-600' }}">{{ \App\Support\Money::format($c['amount']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="px-5 py-8 text-center text-slate-400">{{ __('Nothing outstanding — every recorded transaction is matched.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@unless ($isDone)
    <script>
        (function () {
            var selectAll = document.getElementById('select-all-lines');
            var bulkButton = document.getElementById('bulk-remove-button');

            function checkboxes() {
                return Array.prototype.slice.call(document.querySelectorAll('.line-checkbox'));
            }

            function refreshBulkButton() {
                var anyChecked = checkboxes().some(function (box) { return box.checked; });
                bulkButton.disabled = ! anyChecked;
            }

            if (selectAll) {
                selectAll.addEventListener('change', function () {
                    checkboxes().forEach(function (box) { box.checked = selectAll.checked; });
                    refreshBulkButton();
                });
            }

            checkboxes().forEach(function (box) {
                box.addEventListener('change', refreshBulkButton);
            });

            refreshBulkButton();
        })();
    </script>
@endunless
@endsection
