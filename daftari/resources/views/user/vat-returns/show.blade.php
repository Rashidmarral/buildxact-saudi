@extends('layouts.app')

@section('title', __('VAT Return Period'))

@section('content')
<div class="max-w-2xl">
    <a href="{{ route('app.reports.vat-returns.index') }}" class="text-sm text-slate-400 hover:text-slate-600">{{ __('← VAT Return Filings') }}</a>
    <div class="flex items-center justify-between mt-1 mb-6">
        <h1 class="text-xl font-bold text-slate-900">{{ $period->period_start->format('Y-m-d') }} — {{ $period->period_end->format('Y-m-d') }}</h1>
        <div class="flex items-center gap-4">
            <a href="{{ route('app.reports.vat-returns.pdf', $period) }}" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('Download PDF') }}</a>
            <form method="POST" action="{{ route('app.reports.vat-returns.destroy', $period) }}" data-confirm="{{ __('Delete this period? Any later period that picked up its carried-forward credit will no longer have it auto-filled.') }}">
                @csrf @method('DELETE')
                <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Delete') }}</button>
            </form>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-4">
        <div class="grid sm:grid-cols-2 gap-4">
            <div>
                <p class="text-xs text-slate-400">{{ __('Output tax (sales)') }}</p>
                <p class="text-sm font-semibold text-slate-900 mt-1">{{ \App\Support\Money::format($period->output_tax) }}</p>
            </div>
            <div>
                <p class="text-xs text-slate-400">{{ __('Net recoverable input tax') }}</p>
                <p class="text-sm font-semibold text-slate-900 mt-1">{{ \App\Support\Money::format($period->net_recoverable_input_tax) }}</p>
                <p class="text-xs text-slate-400 mt-1">{{ __('Input tax — purchases') }}: {{ \App\Support\Money::format($period->input_tax_purchases) }} · {{ __('Input tax — expenses') }}: {{ \App\Support\Money::format($period->expense_tax) }}</p>
            </div>
            <div>
                <p class="text-xs text-slate-400">{{ __('Credit brought forward') }}</p>
                <p class="text-sm font-semibold text-slate-900 mt-1">{{ \App\Support\Money::format($period->credit_brought_forward) }}</p>
            </div>
            <div>
                <p class="text-xs text-slate-400">{{ __('Net position before carry-forward') }}</p>
                <p class="text-sm font-semibold text-slate-900 mt-1">{{ \App\Support\Money::format($period->output_tax - $period->net_recoverable_input_tax) }}</p>
            </div>
        </div>

        <div class="border-t border-slate-100 pt-4 grid sm:grid-cols-2 gap-4">
            <div>
                <p class="text-xs text-slate-400">{{ __('Amount payable') }}</p>
                <p class="text-xl font-bold {{ $period->remainingBalance() > 0.004 ? 'text-red-600' : 'text-slate-400' }} mt-1">{{ \App\Support\Money::format($period->amount_payable) }}</p>
                @if ($period->amount_payable > 0.004)
                    @if ($period->remainingBalance() > 0.004)
                        <p class="text-xs text-red-500 mt-1">{{ __('Remaining: :amount', ['amount' => \App\Support\Money::format($period->remainingBalance())]) }}</p>
                    @elseif ($period->overpaidAmount() > 0.004)
                        <p class="text-xs text-emerald-600 mt-1">{{ __('Overpaid by :amount', ['amount' => \App\Support\Money::format($period->overpaidAmount())]) }}</p>
                    @else
                        <p class="text-xs text-emerald-600 mt-1">{{ __('Paid') }}</p>
                    @endif
                @endif
            </div>
            <div>
                <p class="text-xs text-slate-400">{{ __('Credit carried forward to next period') }}</p>
                <p class="text-xl font-bold {{ $period->totalCreditCarriedForward() > 0.004 ? 'text-emerald-600' : 'text-slate-400' }} mt-1">{{ \App\Support\Money::format($period->totalCreditCarriedForward()) }}</p>
                @if ($period->credit_carried_forward > 0.004 && $period->cash_credit_carried_forward > 0.004)
                    <p class="text-xs text-slate-400 mt-1">{{ __('Input tax: :input · Overpayment: :cash', ['input' => \App\Support\Money::format($period->credit_carried_forward), 'cash' => \App\Support\Money::format($period->cash_credit_carried_forward)]) }}</p>
                @elseif ($period->cash_credit_carried_forward > 0.004)
                    <p class="text-xs text-slate-400 mt-1">{{ __('From an overpaid SADAD payment') }}</p>
                @endif
            </div>
        </div>

        @if ($period->notes)
            <div class="border-t border-slate-100 pt-4">
                <p class="text-xs text-slate-400 mb-1">{{ __('Notes') }}</p>
                <p class="text-sm text-slate-700 whitespace-pre-line">{{ $period->notes }}</p>
            </div>
        @endif

        @if ($period->boxes)
            @include('user.reports.partials.vat-boxes', ['boxes' => $period->boxes])
        @endif

        <p class="text-xs text-slate-400 border-t border-slate-100 pt-4">{{ __('Recorded by :name on :date.', ['name' => $period->creator?->name ?: '—', 'date' => $period->created_at->format('Y-m-d')]) }}</p>
    </div>

    @if ($period->amount_payable > 0.004)
        <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-4 mt-6">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-semibold text-slate-900">{{ __('SADAD Payments') }}</h2>
                <div class="text-right">
                    <p class="text-xs text-slate-400">{{ __('Remaining balance') }}</p>
                    <p class="text-lg font-bold {{ $period->remainingBalance() > 0.004 ? 'text-red-600' : 'text-emerald-600' }}">{{ \App\Support\Money::format($period->remainingBalance()) }}</p>
                    @if ($period->overpaidAmount() > 0.004)
                        <p class="text-xs text-emerald-600 mt-1">{{ __('Overpaid by :amount — carried forward as a credit toward your next VAT return.', ['amount' => \App\Support\Money::format($period->overpaidAmount())]) }}</p>
                    @endif
                </div>
            </div>

            @if ($period->payments->isNotEmpty())
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-xs text-slate-400 text-left">
                            <th class="pb-2">{{ __('Date') }}</th>
                            <th class="pb-2">{{ __('Bank account') }}</th>
                            <th class="pb-2">{{ __('Reference') }}</th>
                            <th class="pb-2 text-right">{{ __('Amount') }}</th>
                            <th class="pb-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @php($latestPaymentId = $period->payments->max('id'))
                        @foreach ($period->payments as $payment)
                            <tr class="border-t border-slate-100">
                                <td class="py-2">{{ $payment->paid_at->format('Y-m-d') }}</td>
                                <td class="py-2">{{ $payment->bankAccount->name }}</td>
                                <td class="py-2">{{ $payment->reference ?: '—' }}</td>
                                <td class="py-2 text-right">{{ \App\Support\Money::format($payment->amount) }}</td>
                                <td class="py-2 text-right">
                                    @if ($payment->id === $latestPaymentId)
                                        <form method="POST" action="{{ route('app.reports.vat-returns.payments.destroy', [$period, $payment]) }}" data-confirm="{{ __('Remove this payment? You can record it again with the correct details afterward.') }}">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="text-xs font-semibold text-red-600 hover:underline">{{ __('Remove') }}</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            @if ($period->remainingBalance() > 0.004)
                <form method="POST" action="{{ route('app.reports.vat-returns.sadad-payment', $period) }}" class="border-t border-slate-100 pt-4 grid sm:grid-cols-2 gap-4">
                    @csrf
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Paid from') }}</label>
                        <select name="bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('Select a bank account') }}</option>
                            @foreach ($bankAccounts as $account)
                                <option value="{{ $account->id }}" @selected(old('bank_account_id') == $account->id)>{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Payment date') }}</label>
                        <input type="date" name="paid_at" value="{{ old('paid_at', now()->toDateString()) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Amount') }}</label>
                        <input type="number" step="0.01" min="0.01" name="amount" value="{{ old('amount', $period->remainingBalance()) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <p class="text-xs text-slate-400 mt-1">{{ __('Paying more than the remaining balance is fine — the extra carries forward as a credit toward your next return.') }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('SADAD reference (optional)') }}</label>
                        <input type="text" name="reference" value="{{ old('reference') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div class="sm:col-span-2">
                        <button type="submit" class="w-full sm:w-auto rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Record SADAD Payment') }}</button>
                    </div>
                </form>

                @if ($linkableEntries->isNotEmpty())
                    <div class="border-t border-slate-100 pt-4">
                        <h3 class="text-sm font-semibold text-slate-900">{{ __('Or link a payment you already recorded as a manual entry') }}</h3>
                        <p class="text-xs text-slate-400 mt-1 mb-3">{{ __('Each of these already debits VAT Output and credits a bank account — exactly what a SADAD payment looks like. Linking one claims it as this period\'s own payment instead of posting a new entry, so nothing is counted twice.') }}</p>
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-xs text-slate-400 text-left">
                                    <th class="pb-2">{{ __('Date') }}</th>
                                    <th class="pb-2">{{ __('Entry') }}</th>
                                    <th class="pb-2">{{ __('Bank account') }}</th>
                                    <th class="pb-2 text-right">{{ __('Amount') }}</th>
                                    <th class="pb-2"></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($linkableEntries as $candidate)
                                    <tr class="border-t border-slate-100">
                                        <td class="py-2">{{ $candidate->entry->entry_date->format('Y-m-d') }}</td>
                                        <td class="py-2"><a href="{{ route('app.journals.show', $candidate->entry) }}" class="text-brand-700 hover:underline">{{ $candidate->entry->entry_number }}</a></td>
                                        <td class="py-2 text-slate-500">{{ $candidate->bank_account->name }}</td>
                                        <td class="py-2 text-right">{{ \App\Support\Money::format($candidate->amount) }}</td>
                                        <td class="py-2 text-right">
                                            <form method="POST" action="{{ route('app.reports.vat-returns.link-payment', $period) }}" data-confirm="{{ __('Link this entry as this period\'s SADAD payment?') }}">
                                                @csrf
                                                <input type="hidden" name="journal_entry_id" value="{{ $candidate->entry->id }}">
                                                <button type="submit" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Link') }}</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
        </div>
    @endif
</div>
@endsection
