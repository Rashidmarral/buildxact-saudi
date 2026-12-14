@extends('layouts.app')

@section('title', __('Deposit slip'))

@section('content')
@include('user.bank-accounts.partials.tabs')
@php $money = fn ($v) => \App\Support\Money::format((float) $v); @endphp

<div class="mb-6">
    <h1 class="text-2xl font-semibold text-slate-900">{{ __('Deposit slip') }}</h1>
    <p class="mt-1 text-sm text-slate-500">{{ __('Take the cash and cleared cheques you have been holding to the bank in one deposit. The books record one transfer for the total — the same single line your bank statement shows — and keep a list of the receipts it carried.') }}</p>
</div>

@if ($cashAccounts->isEmpty() || $bankAccounts->isEmpty())
    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">{{ __('You need at least one cash account (where receipts are held) and one bank account to make a deposit.') }}</div>
@else
    <form method="GET" action="{{ route('app.bank-deposits.create') }}" class="mb-5 flex flex-wrap items-end gap-3 rounded-xl border border-slate-100 bg-white p-4">
        <div>
            <label class="block text-xs font-medium text-slate-500">{{ __('Cash account holding the receipts') }}</label>
            <select name="from" class="mt-1 rounded-lg border border-slate-200 text-sm" onchange="this.form.submit()">
                <option value="">—</option>
                @foreach ($cashAccounts as $a)
                    <option value="{{ $a->id }}" @selected($from && $from->id === $a->id)>{{ $a->name }} — {{ __(':amount waiting', ['amount' => $money($waiting[$a->id] ?? 0)]) }}</option>
                @endforeach
            </select>
        </div>
        <noscript><button class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">{{ __('Show') }}</button></noscript>
    </form>

    @if ($from)
        @if ($receipts->isEmpty())
            <div class="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">{{ __('Nothing is waiting to be deposited from :account.', ['account' => $from->name]) }}</div>
        @else
            <form method="POST" action="{{ route('app.bank-deposits.store') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="from_bank_account_id" value="{{ $from->id }}">
                @error('receipt_ids')<p class="rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ $message }}</p>@enderror

                <div class="overflow-x-auto rounded-xl border border-slate-100 bg-white">
                    <table class="w-full text-sm">
                        <thead><tr class="border-b border-slate-100 text-left text-slate-500">
                            <th class="px-4 py-3"><input type="checkbox" onclick="document.querySelectorAll('.dep-receipt').forEach(c => { c.checked = this.checked; c.dispatchEvent(new Event('change', {bubbles: true})) })" aria-label="{{ __('Select all') }}"></th>
                            <th class="px-4 py-3 font-medium">{{ __('Date') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('Receipt') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('Method') }}</th>
                            <th class="px-4 py-3 font-medium">{{ __('Cheque no.') }}</th>
                            <th class="px-4 py-3 text-right font-medium">{{ __('Amount') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($receipts as $r)
                                <tr class="border-b border-slate-50 last:border-0">
                                    <td class="px-4 py-2"><input type="checkbox" name="receipt_ids[]" value="{{ $r->id }}" class="dep-receipt" data-amount="{{ $r->amount }}" @checked(is_array(old('receipt_ids')) && in_array($r->id, old('receipt_ids'))) onchange="window.__depTotal && window.__depTotal()"></td>
                                    <td class="px-4 py-2">{{ \App\Support\PlatformFormat::date($r->date) }}</td>
                                    <td class="px-4 py-2 font-medium text-slate-800">{{ $r->voucher_number }}</td>
                                    <td class="px-4 py-2 text-slate-500">{{ $r->method === 'cheque' ? __('Cheque') : __('Cash') }}</td>
                                    <td class="px-4 py-2 text-slate-500">{{ $r->cheque_number ?: '—' }}</td>
                                    <td class="px-4 py-2 text-right">{{ $money($r->amount) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="grid gap-4 rounded-xl border border-slate-100 bg-white p-4 sm:grid-cols-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-500">{{ __('Deposit into') }}</label>
                        <select name="to_bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
                            @foreach ($bankAccounts as $b)
                                <option value="{{ $b->id }}" @selected((int) old('to_bank_account_id') === $b->id)>{{ $b->name }}</option>
                            @endforeach
                        </select>
                        @error('to_bank_account_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-500">{{ __('Deposit date') }}</label>
                        <input type="date" name="date" required value="{{ old('date', now()->toDateString()) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
                        @error('date')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-500">{{ __('Bank slip number (optional)') }}</label>
                        <input type="text" name="slip_reference" maxlength="100" value="{{ old('slip_reference') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
                    </div>
                    <div>
                        <div class="text-xs font-medium text-slate-500">{{ __('Total to deposit') }}</div>
                        <div id="dep-total" class="mt-1 text-xl font-semibold text-slate-900">{{ $money(0) }}</div>
                    </div>
                </div>
                <button class="rounded-lg bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Record deposit') }}</button>
            </form>
            <script>
                window.__depTotal = function () {
                    var t = 0;
                    document.querySelectorAll('.dep-receipt:checked').forEach(function (c) { t += parseFloat(c.dataset.amount) || 0; });
                    document.getElementById('dep-total').textContent = t.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
                };
                window.__depTotal();
            </script>
        @endif
    @endif
@endif
@endsection
