@extends('layouts.app')

@section('title', $recurringJournalEntry->exists ? __('Edit Recurring Journal Entry') : __('New Recurring Journal Entry'))

@section('content')
@php
    $existingLines = $recurringJournalEntry->exists ? $recurringJournalEntry->lines : collect();
@endphp

<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $recurringJournalEntry->exists ? __('Edit recurring journal entry') : __('New recurring journal entry') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('A balanced journal entry is posted automatically each time this schedule runs — for monthly depreciation, accruals, and similar adjustments.') }}</p>
    </div>
    <div class="flex items-center gap-3">
        <button type="submit" form="recurring-journal-entry-form" class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save') }}</button>
        <a href="{{ route('app.recurring-journal-entries.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
    </div>
</div>

@if ($errors->any())
    <div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
        <ul class="list-disc ps-4">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ $recurringJournalEntry->exists ? route('app.recurring-journal-entries.update', $recurringJournalEntry) : route('app.recurring-journal-entries.store') }}" id="recurring-journal-entry-form" class="space-y-6">
    @csrf
    @if ($recurringJournalEntry->exists) @method('PUT') @endif

    <div class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
        <div class="lg:col-span-3">
            <label class="block text-sm font-medium text-slate-700">{{ __('Title') }}</label>
            <input type="text" name="title" required value="{{ old('title', $recurringJournalEntry->title) }}" placeholder="{{ __('e.g. Monthly office rent accrual') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Frequency') }}</label>
            <select name="frequency" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                @foreach (['weekly' => __('Weekly'), 'monthly' => __('Monthly'), 'quarterly' => __('Quarterly'), 'yearly' => __('Yearly')] as $value => $label)
                    <option value="{{ $value }}" @selected(old('frequency', $recurringJournalEntry->frequency ?? 'monthly') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Start date') }}</label>
            <input type="date" name="start_date" value="{{ old('start_date', optional($recurringJournalEntry->start_date)->format('Y-m-d')) }}" required @if($recurringJournalEntry->exists) readonly @endif class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 read-only:bg-slate-50 read-only:text-slate-400">
            <p class="text-xs text-slate-400 mt-1">{{ __('The first posting date — cannot be changed after creation.') }}</p>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('End date') }} <span class="text-slate-400">({{ __('optional') }})</span></label>
            <input type="date" name="end_date" value="{{ old('end_date', optional($recurringJournalEntry->end_date)->format('Y-m-d')) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
            <h3 class="font-semibold text-slate-900">{{ __('Journal lines') }}</h3>
            <button type="button" id="add-row" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('+ Add line') }}</button>
        </div>
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="py-2 pe-3 font-medium">{{ __('Account') }}</th>
                    <th class="py-2 pe-3 font-medium text-end w-32">{{ __('Debit') }}</th>
                    <th class="py-2 pe-3 font-medium text-end w-32">{{ __('Credit') }}</th>
                    <th class="py-2 pe-3 font-medium">{{ __('Memo') }}</th>
                    @if ($costCenters->isNotEmpty())
                        <th class="py-2 pe-3 font-medium">{{ __('Cost centre') }}</th>
                    @endif
                    <th class="py-2 w-8"></th>
                </tr>
            </thead>
            <tbody id="lines-body"></tbody>
            <tfoot>
                <tr class="border-t-2 border-slate-800 font-semibold text-slate-900">
                    <td class="py-2 pe-3">{{ __('Total') }}</td>
                    <td class="py-2 pe-3 text-end" id="total-debit">0.00</td>
                    <td class="py-2 pe-3 text-end" id="total-credit">0.00</td>
                    <td colspan="{{ $costCenters->isNotEmpty() ? 3 : 2 }}"></td>
                </tr>
            </tfoot>
        </table>
        <p id="balance-warning" class="mt-2 text-xs font-medium text-red-600" hidden>{{ __('Total debits must equal total credits before this can be saved.') }}</p>
    </div>
</form>

@php
    $accountsForJs = $accounts->map(fn ($a) => ['id' => $a->id, 'label' => $a->code.' — '.$a->name]);
    $existingLinesForJs = $existingLines->map(function ($l) {
        return ['account_id' => $l->account_id, 'cost_center_id' => $l->cost_center_id, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit, 'memo' => $l->memo];
    });
    $costCentersForJs = $costCenters->map(fn ($cc) => ['id' => $cc->id, 'label' => $cc->label()]);
@endphp
<script>
const accounts = @json($accountsForJs);
const existingLines = @json($existingLinesForJs);
const costCenters = @json($costCentersForJs);

const tbody = document.getElementById('lines-body');
let rowIndex = 0;

// Security audit (forms pass): a custom chart-of-accounts Account's
// name is free text a company itself chose (Account::label() = code +
// name), and a recurring journal entry's own memo is free text too
// (nullable|string|max:255, no HTML stripping) — both used to be
// interpolated unescaped, the account label into <option> text content
// (a `</select>` in the name would close the select and let the rest
// render as real, attacker-controlled HTML) and the memo into an input
// value attribute.
function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function accountOptions(selectedId) {
    return accounts.map(a => `<option value="${a.id}" ${String(a.id) === String(selectedId) ? 'selected' : ''}>${escapeHtml(a.label)}</option>`).join('');
}

function costCenterOptions(selectedId) {
    return costCenters.map(c => `<option value="${c.id}" ${String(c.id) === String(selectedId) ? 'selected' : ''}>${escapeHtml(c.label)}</option>`).join('');
}

function addRow(line = {}) {
    const idx = rowIndex++;
    const tr = document.createElement('tr');
    tr.className = 'border-b border-slate-50';
    tr.innerHTML = `
        <td class="py-2 pe-3">
            <select name="lines[${idx}][account_id]" required class="w-full">
                <option value="">${@json(__('Select an account'))}</option>
                ${accountOptions(line.account_id)}
            </select>
        </td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" name="lines[${idx}][debit]" data-role="debit" value="${line.debit || ''}" class="w-full rounded-lg border border-slate-200 text-end text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" name="lines[${idx}][credit]" data-role="credit" value="${line.credit || ''}" class="w-full rounded-lg border border-slate-200 text-end text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><input type="text" name="lines[${idx}][memo]" value="${escapeHtml(line.memo || '')}" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        ${costCenters.length > 0 ? `<td class="py-2 pe-3">
            <select name="lines[${idx}][cost_center_id]" class="w-full">
                <option value="">${@json(__('None'))}</option>
                ${costCenterOptions(line.cost_center_id)}
            </select>
        </td>` : ''}
        <td class="py-2 text-end"><button type="button" class="remove-row text-slate-400 hover:text-red-600">✕</button></td>
    `;
    tbody.appendChild(tr);

    // "31 blade files app-wide use a bare <select> for account_id with
    // no type-ahead library" — this session's own earlier work (per-
    // client/supplier/bank GL sub-accounts) has grown this list well
    // past what a plain dropdown stays usable for.
    window.initSearchableSelect(tr.querySelector('select'));

    const debitInput = tr.querySelector('[data-role="debit"]');
    const creditInput = tr.querySelector('[data-role="credit"]');
    debitInput.addEventListener('input', () => { if (parseFloat(debitInput.value) > 0) creditInput.value = ''; recalc(); });
    creditInput.addEventListener('input', () => { if (parseFloat(creditInput.value) > 0) debitInput.value = ''; recalc(); });
    tr.querySelector('.remove-row').addEventListener('click', () => { tr.remove(); recalc(); });
}

function recalc() {
    let totalDebit = 0, totalCredit = 0;
    tbody.querySelectorAll('tr').forEach(tr => {
        totalDebit += parseFloat(tr.querySelector('[data-role="debit"]').value) || 0;
        totalCredit += parseFloat(tr.querySelector('[data-role="credit"]').value) || 0;
    });
    document.getElementById('total-debit').textContent = totalDebit.toFixed(2);
    document.getElementById('total-credit').textContent = totalCredit.toFixed(2);
    document.getElementById('balance-warning').hidden = Math.abs(totalDebit - totalCredit) < 0.01;
}

document.getElementById('add-row').addEventListener('click', () => { addRow(); recalc(); });

// app.js loads as a type="module" script, which (like a classic `defer`
// script) only ever runs after the document has finished parsing — this
// inline, non-module script runs immediately as the parser reaches it,
// well before that. Calling addRow() (and therefore
// window.initSearchableSelect, defined in app.js) has to wait for
// DOMContentLoaded, same convention already used for every Chart.js
// chart elsewhere in the app (see resources/views/user/dashboard.blade.php).
document.addEventListener('DOMContentLoaded', () => {
    if (existingLines.length) {
        existingLines.forEach(line => addRow(line));
    } else {
        addRow();
        addRow();
    }
    recalc();
});
</script>
@endsection
