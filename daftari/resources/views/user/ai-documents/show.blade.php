@extends('layouts.app')

@section('title', __('Review Document'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $draft->file_original_name }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Uploaded by :name on :date', ['name' => $draft->creator?->name ?? __('Unknown'), 'date' => $draft->created_at->format('Y-m-d H:i')]) }}</p>
    </div>
    <a href="{{ route('app.ai-documents.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
</div>

@if (session('status'))
    <div class="mb-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
        <ul class="list-disc ps-4">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="grid lg:grid-cols-2 gap-6">
    <div class="bg-white rounded-xl border border-slate-100 p-4">
        <h3 class="font-semibold text-slate-900 mb-3">{{ __('Uploaded document') }}</h3>
        @if (str_starts_with($draft->file_mime_type, 'image/'))
            <img src="{{ route('app.ai-documents.file', $draft) }}" alt="{{ $draft->file_original_name }}" class="w-full rounded-lg border border-slate-100">
        @else
            <a href="{{ route('app.ai-documents.file', $draft) }}" target="_blank" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-brand-700 hover:border-slate-300">{{ __('Open PDF') }}</a>
        @endif
    </div>

    <div class="space-y-6">
        @if ($draft->status === 'processing')
            <div class="bg-white rounded-xl border border-slate-100 p-6 text-center">
                <p class="text-sm text-slate-500">{{ __('The AI is reading this document — refresh in a moment.') }}</p>
            </div>
        @elseif ($draft->status === 'needs_review')
            <div class="bg-white rounded-xl border border-slate-100 p-4">
                <h3 class="font-semibold text-slate-900 mb-2">{{ __('AI assessment') }}</h3>
                <dl class="text-sm space-y-1">
                    <div class="flex justify-between"><dt class="text-slate-500">{{ __('Classification') }}</dt><dd class="font-medium text-slate-800">{{ $draft->classification ? ucfirst(str_replace('_', ' ', $draft->classification)) : '—' }}</dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">{{ __('Confidence') }}</dt><dd class="font-medium text-slate-800">{{ $draft->confidence !== null ? number_format($draft->confidence * 100, 0).'%' : '—' }}</dd></div>
                </dl>
                @if ($draft->reasoning)
                    <p class="mt-2 text-xs text-slate-500">{{ $draft->reasoning }}</p>
                @endif
            </div>

            <form method="POST" action="{{ route('app.ai-documents.update', $draft) }}" id="draft-update-form" class="bg-white rounded-xl border border-slate-100 p-6 space-y-4">
                @csrf
                @method('PUT')
                <div class="grid sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Vendor / Party') }}</label>
                        <input type="text" name="vendor_name" value="{{ old('vendor_name', $draft->vendor_name) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Date') }}</label>
                        <input type="date" name="document_date" value="{{ old('document_date', $draft->document_date?->toDateString()) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Document #') }}</label>
                        <input type="text" name="document_number" value="{{ old('document_number', $draft->document_number) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                </div>

                <div>
                    <div class="flex items-center justify-between mb-2">
                        <h3 class="font-semibold text-slate-900">{{ __('Journal lines') }}</h3>
                        <button type="button" id="add-row" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('+ Add line') }}</button>
                    </div>
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-slate-500 border-b border-slate-100">
                                <th class="py-2 pe-3 font-medium">{{ __('Account') }}</th>
                                <th class="py-2 pe-3 font-medium text-end w-28">{{ __('Debit') }}</th>
                                <th class="py-2 pe-3 font-medium text-end w-28">{{ __('Credit') }}</th>
                                <th class="py-2 pe-3 font-medium">{{ __('Memo') }}</th>
                                <th class="py-2 w-8"></th>
                            </tr>
                        </thead>
                        <tbody id="lines-body"></tbody>
                        <tfoot>
                            <tr class="border-t-2 border-slate-800 font-semibold text-slate-900">
                                <td class="py-2 pe-3">{{ __('Total') }}</td>
                                <td class="py-2 pe-3 text-end" id="total-debit">0.00</td>
                                <td class="py-2 pe-3 text-end" id="total-credit">0.00</td>
                                <td colspan="2"></td>
                            </tr>
                        </tfoot>
                    </table>
                    <p id="balance-warning" class="mt-2 text-xs font-medium text-red-600" hidden>{{ __('Total debits must equal total credits before this can be approved.') }}</p>
                </div>

                <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Save changes') }}</button>
            </form>

            <div class="flex items-center gap-3">
                <form method="POST" action="{{ route('app.ai-documents.approve', $draft) }}">
                    @csrf
                    <button type="submit" class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Approve & Post') }}</button>
                </form>
                <form method="POST" action="{{ route('app.ai-documents.reject', $draft) }}" class="flex items-center gap-2">
                    @csrf
                    <input type="text" name="rejection_reason" placeholder="{{ __('Reason (optional)') }}" class="rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <button type="submit" class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-600 hover:border-red-300">{{ __('Reject') }}</button>
                </form>
            </div>
        @elseif ($draft->status === 'approved')
            <div class="bg-white rounded-xl border border-slate-100 p-6">
                <p class="text-sm text-emerald-700 font-medium">{{ __('Approved and posted.') }}</p>
                <a href="{{ route('app.journals.show', $draft->journal_entry_id) }}" class="mt-2 inline-block text-sm text-brand-700 hover:underline">{{ __('View the posted journal entry') }}</a>
            </div>
        @elseif ($draft->status === 'rejected')
            <div class="bg-white rounded-xl border border-slate-100 p-6">
                <p class="text-sm text-slate-600 font-medium">{{ __('Rejected.') }}</p>
                @if ($draft->rejection_reason)
                    <p class="mt-1 text-sm text-slate-500">{{ $draft->rejection_reason }}</p>
                @endif
                <form method="POST" action="{{ route('app.ai-documents.destroy', $draft) }}" class="mt-3" onsubmit="return confirm('{{ __('Delete this document?') }}')">
                    @csrf @method('DELETE')
                    <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Delete') }}</button>
                </form>
            </div>
        @elseif ($draft->status === 'failed')
            <div class="bg-white rounded-xl border border-slate-100 p-6">
                <p class="text-sm text-red-700 font-medium">{{ __('The AI could not read this document.') }}</p>
                @if ($draft->ai_error)
                    <p class="mt-1 text-sm text-slate-500">{{ $draft->ai_error }}</p>
                @endif
                <form method="POST" action="{{ route('app.ai-documents.destroy', $draft) }}" class="mt-3" onsubmit="return confirm('{{ __('Delete this document?') }}')">
                    @csrf @method('DELETE')
                    <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Delete') }}</button>
                </form>
            </div>
        @endif
    </div>
</div>

@if ($draft->status === 'needs_review')
<script>
const accounts = @json($accounts->map(fn ($a) => ['id' => $a->id, 'label' => $a->code.' — '.$a->name]));
const tbody = document.getElementById('lines-body');
let rowIndex = 0;

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function accountOptions() {
    return accounts.map(a => `<option value="${a.id}">${escapeHtml(a.label)}</option>`).join('');
}

function addRow(prefill) {
    const idx = rowIndex++;
    const tr = document.createElement('tr');
    tr.className = 'border-b border-slate-50';
    tr.innerHTML = `
        <td class="py-2 pe-3">
            <select name="lines[${idx}][account_id]" required class="w-full">
                <option value="">${@json(__('Select an account'))}</option>
                ${accountOptions()}
            </select>
        </td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" name="lines[${idx}][debit]" data-role="debit" value="${prefill?.debit ?? ''}" class="w-full rounded-lg border border-slate-200 text-end text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" name="lines[${idx}][credit]" data-role="credit" value="${prefill?.credit ?? ''}" class="w-full rounded-lg border border-slate-200 text-end text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><input type="text" name="lines[${idx}][memo]" value="${escapeHtml(prefill?.memo ?? '')}" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 text-end"><button type="button" class="remove-row text-slate-400 hover:text-red-600">✕</button></td>
    `;
    tbody.appendChild(tr);

    const accountSelect = tr.querySelector('select');
    if (prefill?.account_id) {
        accountSelect.value = String(prefill.account_id);
    }
    if (window.initSearchableSelect) {
        window.initSearchableSelect(accountSelect);
    }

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

const existingLines = @json($draft->lines ?? []);

document.addEventListener('DOMContentLoaded', () => {
    if (existingLines.length > 0) {
        existingLines.forEach(line => addRow(line));
    } else {
        addRow();
        addRow();
    }
    recalc();
});
</script>
@endif
@endsection
