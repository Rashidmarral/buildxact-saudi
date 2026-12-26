@extends('layouts.app')

@section('title', __('New Income Tax Estimate'))

@section('content')
<div class="max-w-2xl">
    <h1 class="text-xl font-bold text-slate-900 mb-1">{{ __('New Income Tax Estimate') }}</h1>
    <p class="text-sm text-slate-500 mb-6">{{ __('A company owned (in whole or part) by a non-Saudi, non-GCC shareholder pays 20% corporate income tax on that share of adjusted profit, instead of Zakat. Starts from your real posted profit before tax instead of a manual figure.') }}</p>

    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 mb-6">
        {{ __('This is an estimate for internal planning only. Your official income tax return must be filed and verified through ZATCA\'s own portal — consult a qualified tax adviser before relying on this figure. Costs lacking proper support (contracts, invoices, receipts) may be disallowed by ZATCA; enter them under "Disallowed expenses" below.') }}
    </div>

    <form method="GET" action="{{ route('app.income-tax.create') }}" class="flex items-end gap-3 mb-6">
        <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Recalculate profit as of') }}</label>
            <input type="date" name="as_of" value="{{ $asOf->format('Y-m-d') }}" class="rounded-lg border border-slate-200 text-sm">
        </div>
        <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Refresh') }}</button>
    </form>

    <form method="POST" action="{{ route('app.income-tax.store') }}" class="bg-white rounded-xl border border-slate-100 p-6 space-y-4">
        @csrf
        <input type="hidden" name="period_end_date" value="{{ $asOf->format('Y-m-d') }}">

        <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Period ending') }}</label>
            <p class="text-sm font-semibold text-slate-900">{{ $asOf->format('Y-m-d') }}</p>
        </div>

        <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Profit before tax (from your posted ledger)') }}</label>
            <p class="text-sm font-semibold text-slate-900">{{ number_format($profitBeforeTax, 2) }}</p>
            <p class="text-xs text-slate-400 mt-1">{{ __('Locked to your posted ledger as of the date above — it cannot be typed over. Change the date and refresh to recalculate.') }}</p>
        </div>

        <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Non-Saudi / non-GCC ownership (%)') }}</label>
            <input type="number" step="0.01" min="0" max="100" name="non_saudi_ownership_percent" value="{{ old('non_saudi_ownership_percent', 100) }}" class="w-full rounded-lg border border-slate-200 text-sm">
            <p class="text-xs text-slate-400 mt-1">{{ __('100% for a wholly non-Saudi/non-GCC-owned company. A mixed-ownership company Zakats on the rest of the profit separately.') }}</p>
        </div>

        <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Disallowed expenses (add back to profit)') }}</label>
            <input type="number" step="0.01" name="disallowed_expenses" value="{{ old('disallowed_expenses', 0) }}" class="w-full rounded-lg border border-slate-200 text-sm">
            <p class="text-xs text-slate-400 mt-1">{{ __('Costs ZATCA may disallow for lack of support — e.g. payments to individuals with no contract or invoice, non-deductible penalties.') }}</p>
        </div>

        <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Other adjustments (+/-)') }}</label>
            <input type="number" step="0.01" name="other_adjustments" value="{{ old('other_adjustments', 0) }}" class="w-full rounded-lg border border-slate-200 text-sm">
            <p class="text-xs text-slate-400 mt-1">{{ __('Anything else not already covered above — e.g. a provision deductible only once actually paid.') }}</p>
        </div>

        <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Notes (optional)') }}</label>
            <textarea name="notes" rows="2" class="w-full rounded-lg border border-slate-200 text-sm">{{ old('notes') }}</textarea>
        </div>

        <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Calculate') }}</button>
    </form>
</div>
@endsection
