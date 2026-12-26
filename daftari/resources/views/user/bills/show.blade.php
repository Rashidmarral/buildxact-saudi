@extends('layouts.app')

@section('title', $bill->bill_number)

@section('content')
<div class="flex items-center justify-between mb-6 print:hidden">
    <div class="flex items-center gap-3">
        <h2 class="text-lg font-semibold text-slate-900">{{ $bill->bill_number }}</h2>
        @include('user.bills.partials.status-badge', ['status' => $bill->status])
        @include('user.bills.partials.payment-status-badge', ['paymentStatus' => $bill->paymentStatus()])
    </div>
    <div class="flex items-center gap-3">
        @if ($bill->status === 'draft')
            <form method="POST" action="{{ route('app.bills.post', $bill) }}">
                @csrf
                <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Post bill') }}</button>
            </form>
        @elseif ($bill->canBeDecidedBy(auth()->user()))
            <form method="POST" action="{{ route('app.bills.approve', $bill) }}">
                @csrf
                <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Approve & post') }}</button>
            </form>
            <form method="POST" action="{{ route('app.bills.reject', $bill) }}" data-confirm="{{ __('Reject this bill? It will return to draft.') }}">
                @csrf
                <button type="submit" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Reject') }}</button>
            </form>
        @endif
        @if (! in_array($bill->status, ['void', 'pending_approval'], true))
            <form method="POST" action="{{ route('app.bills.void', $bill) }}" data-confirm="{{ __('Void this bill?') }}">
                @csrf
                <input type="text" name="reason" maxlength="255" placeholder="{{ __('Reason') }}@if (auth()->user()->company->require_void_reason) *@endif" @if (auth()->user()->company->require_void_reason) required @endif class="rounded-lg border border-slate-200 px-3 py-2 text-sm">
                <button type="submit" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Void') }}</button>
            </form>
        @endif
        @if ($bankAccounts->isNotEmpty() && ! $bill->isFullyPaid())
            <button type="button" onclick="document.getElementById('foreign-payment-panel').classList.toggle('hidden')" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Record payment') }}</button>
        @else
            <a href="{{ route('app.payment-vouchers.create') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Record payment') }}</a>
        @endif
        @if (! $bill->isFullyPaid() && $linkableVouchers->isNotEmpty())
            <button type="button" onclick="document.getElementById('link-payment-panel').classList.toggle('hidden')" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Link Existing Payment') }}</button>
        @endif
        @if (! $bill->isFullyPaid() && $supplierDebits->isNotEmpty())
            <button type="button" onclick="document.getElementById('apply-balance-panel').classList.toggle('hidden')" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Apply supplier balance') }}</button>
        @endif
        @if ($bill->status === 'posted' && $bill->remainingReturnableTotal() > 0.01)
            <a href="{{ route('app.purchase-returns.create') }}?bill_id={{ $bill->id }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Issue purchase return') }}</a>
        @endif
        <a href="{{ route('app.bills.duplicate', $bill) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Duplicate') }}</a>
        <a href="{{ route('app.bills.pdf', $bill) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download PDF') }}</a>
        <button onclick="window.print()" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Print / PDF') }}</button>
    </div>
</div>

@php
    $doc = [
        'type_label' => __('Bill'),
        'type_label_ar' => 'فاتورة مشتريات',
        'number' => $bill->bill_number,
        'date_label' => __('Bill date'),
        'date' => $bill->bill_date,
        'date2_label' => __('Due date'),
        'date2_label_ar' => 'الاستحقاق',
        'date2' => $bill->due_date,
        'ref_no' => $bill->supplier_reference,
        'party_label' => __('Supplier'),
        'party_label_ar' => 'المورد',
        'party' => $bill->supplier,
        'lines' => $bill->items,
        'currency' => $bill->currency,
        'subtotal' => $bill->subtotal,
        'discount_total' => $bill->discount_total,
        'discount_percent' => $bill->discount_type === 'percentage' ? $bill->discount_value : null,
        'vat_total' => $bill->vat_total,
        'total' => $bill->total,
        'extra_rows' => array_values(array_filter([
            $bill->currency !== $bill->company->currency ? [
                'label' => __(':currency equivalent (rate :rate)', ['currency' => $bill->company->currency, 'rate' => rtrim(rtrim(number_format($bill->exchange_rate, 6), '0'), '.')]),
                'value' => round($bill->total * $bill->exchange_rate, 2),
                'currency' => $bill->company->currency,
            ] : null,
            ['label' => __('Paid'), 'value' => $bill->amount_paid],
            \App\Support\Money::balanceRow($bill->balanceDue()),
        ])),
        'notes' => $bill->notes,
    ];
@endphp
<div class="bg-white rounded-xl border border-slate-100 p-8 print:border-0 print:shadow-none">
    @include('documents.print.body', ['doc' => $doc, 'company' => $bill->company, 'template' => $template])
</div>

@if ($bill->billPayments->isNotEmpty())
    @php $linkedVoucherNumbers = $bill->paymentAllocations->pluck('paymentVoucher.voucher_number', 'bill_payment_id'); @endphp
    <div class="bg-white rounded-xl border border-slate-100 p-6 mt-6 print:hidden">
        <h3 class="text-sm font-semibold text-slate-900 mb-2">{{ __('Payments') }}</h3>
        <ul class="text-sm text-slate-600 space-y-1">
            @foreach ($bill->billPayments as $payment)
                <li class="flex items-center gap-3">
                    <span>
                        {{ $payment->paid_at->format('Y-m-d') }} — {{ \App\Support\Money::format($payment->amount) }}
                        @if ($linkedVoucherNumbers->has($payment->id))
                            <span class="ml-1 text-xs text-slate-400">{{ __('(linked from voucher :number)', ['number' => $linkedVoucherNumbers->get($payment->id)]) }}</span>
                        @elseif ($payment->method === 'supplier_balance')
                            <span class="ml-1 text-xs text-slate-400">{{ __('(supplier balance — journal entry :number)', ['number' => $payment->reference]) }}</span>
                        @elseif ($payment->exchange_rate && $bill->currency !== $bill->company->currency)
                            <span class="ml-1 text-xs text-slate-400">{{ __('(paid at rate :rate)', ['rate' => rtrim(rtrim(number_format((float) $payment->exchange_rate, 6, '.', ''), '0'), '.')]) }}</span>
                        @endif
                    </span>
                    @if (($bill->currency !== $bill->company->currency || $payment->method === 'supplier_balance') && ! $linkedVoucherNumbers->has($payment->id))
                        <form method="POST" action="{{ route('app.bills.payments.destroy', [$bill, $payment]) }}" data-confirm="{{ __('Delete this payment?') }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-xs font-semibold text-red-600 hover:underline">{{ __('Delete') }}</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif

@php $assetEligibleLines = $bill->items->filter(fn ($item) => $item->account && $item->account->type === 'asset' && ! $item->account->is_contra); @endphp
@if ($assetEligibleLines->isNotEmpty())
    <div class="bg-white rounded-xl border border-slate-100 p-6 mt-6 print:hidden">
        <h3 class="text-sm font-semibold text-slate-900 mb-1">{{ __('Fixed Assets') }}</h3>
        <p class="text-xs text-slate-400 mb-4">{{ __('A line coded to a Fixed Assets account posts its cost to the ledger when this bill is posted, but still needs to be registered here to appear in the Fixed Asset Register and start depreciation — registering it won\'t post a second entry.') }}</p>
        <ul class="text-sm text-slate-600 space-y-2">
            @foreach ($assetEligibleLines as $item)
                <li class="flex items-center justify-between gap-3">
                    <span>{{ $item->description }} — {{ \App\Support\Money::format($item->quantity * $item->unit_price) }} ({{ $item->account->code }} — {{ $item->account->name }})</span>
                    @if ($item->fixedAsset)
                        <a href="{{ route('app.fixed-assets.show', $item->fixedAsset) }}" class="text-xs font-semibold text-brand-700 hover:underline shrink-0">{{ __('View :code', ['code' => $item->fixedAsset->asset_code]) }}</a>
                    @else
                        <a href="{{ route('app.fixed-assets.create', ['bill_item_id' => $item->id]) }}" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300 shrink-0">{{ __('Register as Fixed Asset') }}</a>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif

@if ($bankAccounts->isNotEmpty() && ! $bill->isFullyPaid())
    <div id="foreign-payment-panel" class="@if (! $errors->hasAny(['amount', 'exchange_rate', 'bank_account_id', 'payment'])) hidden @endif bg-white rounded-xl border border-slate-100 p-6 mt-6 print:hidden">
        <h3 class="text-sm font-semibold text-slate-900 mb-1">{{ __('Record payment') }}</h3>
        <p class="text-xs text-slate-400 mb-4">{{ __('This bill is in :currency. Enter the amount in :currency and the exchange rate the payment was made at — the difference from the rate the bill was booked at (:booked) is posted as an exchange gain or loss.', ['currency' => $bill->currency, 'booked' => rtrim(rtrim(number_format((float) $bill->exchange_rate, 6, '.', ''), '0'), '.')]) }}</p>
        <form method="POST" action="{{ route('app.bills.payments.store', $bill) }}" class="grid gap-3 sm:grid-cols-3">
            @csrf
            <label class="text-xs font-semibold text-slate-600">{{ __('Amount (:currency)', ['currency' => $bill->currency]) }}
                <input type="number" step="0.01" min="0.01" max="{{ $bill->balanceDue() }}" name="amount" value="{{ old('amount', $bill->balanceDue()) }}" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
            </label>
            <label class="text-xs font-semibold text-slate-600">{{ __('Exchange rate') }}
                <input type="number" step="0.000001" min="0.000001" name="exchange_rate" value="{{ old('exchange_rate', rtrim(rtrim(number_format((float) $bill->exchange_rate, 6, '.', ''), '0'), '.')) }}" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
            </label>
            <label class="text-xs font-semibold text-slate-600">{{ __('Date') }}
                <input type="date" name="paid_at" value="{{ old('paid_at', now()->toDateString()) }}" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
            </label>
            <label class="text-xs font-semibold text-slate-600">{{ __('Paid from') }}
                <select name="bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
                    @foreach ($bankAccounts as $account)
                        <option value="{{ $account->id }}" @selected((int) old('bank_account_id') === $account->id)>{{ $account->name }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-xs font-semibold text-slate-600">{{ __('Method') }}
                <select name="method" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
                    <option value="bank_transfer">{{ __('Bank transfer') }}</option>
                    <option value="cash">{{ __('Cash') }}</option>
                    <option value="cheque">{{ __('Cheque') }}</option>
                    <option value="card">{{ __('Card') }}</option>
                </select>
            </label>
            <label class="text-xs font-semibold text-slate-600">{{ __('Reference') }}
                <input type="text" name="reference" maxlength="255" value="{{ old('reference') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm">
            </label>
            <div class="sm:col-span-3">
                <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Record payment') }}</button>
            </div>
        </form>
    </div>
@endif

@if (! $bill->isFullyPaid() && $supplierDebits->isNotEmpty())
    <div id="apply-balance-panel" class="@if (! $errors->has('journal_lines')) hidden @endif bg-white rounded-xl border border-slate-100 p-6 mt-6 print:hidden">
        <h3 class="text-sm font-semibold text-slate-900 mb-1">{{ __('Apply supplier balance') }}</h3>
        <p class="text-xs text-slate-400 mb-4">{{ __('Debits on :supplier\'s account from manual journal entries — for example a prepayment booked before this bill arrived. Applying one marks this bill as paid by it without posting a second ledger entry: the debit is already on the supplier\'s account, so it nets against this bill there. A debit that came from a payment voucher is applied with "Link Existing Payment" instead.', ['supplier' => $bill->supplier->name]) }}</p>

        <form method="POST" action="{{ route('app.bills.apply-supplier-balance', $bill) }}">
            @csrf
            <div class="overflow-x-auto border border-slate-100 rounded-lg">
                <table class="w-full text-sm" id="apply-balance-table">
                    <thead>
                        <tr class="text-left text-slate-500 border-b border-slate-100 bg-slate-50">
                            <th class="px-3 py-2 w-8"></th>
                            <th class="px-3 py-2 font-medium">{{ __('Date') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('Journal entry') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('Description') }}</th>
                            <th class="px-3 py-2 font-medium text-end">{{ __('Debit') }}</th>
                            <th class="px-3 py-2 font-medium text-end">{{ __('Already applied') }}</th>
                            <th class="px-3 py-2 font-medium text-end">{{ __('Remaining') }}</th>
                            <th class="px-3 py-2 font-medium text-end w-36">{{ __('Apply amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($supplierDebits as $row)
                            @php $suggest = min($row->remaining, $bill->balanceDue()); @endphp
                            <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                                <td class="px-3 py-2">
                                    <input type="checkbox" class="apply-balance-checkbox" data-amount-input="apply-balance-amount-{{ $row->line->id }}" data-remaining="{{ number_format($suggest, 2, '.', '') }}">
                                </td>
                                <td class="px-3 py-2 text-slate-600">{{ $row->entry->entry_date->format('Y-m-d') }}</td>
                                <td class="px-3 py-2 font-medium text-slate-900">
                                    <a href="{{ route('app.journals.show', $row->entry) }}" class="text-brand-700 hover:underline">{{ $row->entry->entry_number }}</a>
                                </td>
                                <td class="px-3 py-2 text-slate-600">{{ $row->entry->description }}</td>
                                <td class="px-3 py-2 text-end">{{ \App\Support\Money::format($row->line->debit) }}</td>
                                <td class="px-3 py-2 text-end text-slate-400">{{ $row->applied > 0.004 ? \App\Support\Money::format($row->applied) : '—' }}</td>
                                <td class="px-3 py-2 text-end font-semibold text-slate-900">{{ \App\Support\Money::format($row->remaining) }}</td>
                                <td class="px-3 py-2">
                                    <input type="number" step="0.01" min="0.01" max="{{ $row->remaining }}"
                                        id="apply-balance-amount-{{ $row->line->id }}" name="journal_lines[{{ $row->line->id }}][amount]"
                                        value="{{ number_format($suggest, 2, '.', '') }}" disabled
                                        class="apply-balance-amount w-32 rounded-lg border border-slate-200 text-end text-sm focus:border-brand-500 focus:ring-brand-500 disabled:bg-slate-50 disabled:text-slate-400">
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 bg-slate-50 border border-slate-100 rounded-lg px-4 py-3 text-sm">
                <span class="text-slate-600">{{ __('Balance due on this bill') }}: <span class="font-semibold text-slate-900">{{ \App\Support\Money::format($bill->balanceDue()) }}</span></span>
                <span class="text-slate-600">{{ __('Total selected') }}: <span id="apply-balance-selected-total" class="font-semibold text-slate-900">{{ \App\Support\Money::format(0) }}</span></span>
                <span class="text-slate-600">{{ __('Left to pay') }}: <span id="apply-balance-left" class="font-semibold text-slate-900">{{ \App\Support\Money::format($bill->balanceDue()) }}</span></span>
            </div>

            @error('journal_lines')<p class="text-xs text-red-600 mt-2">{{ $message }}</p>@enderror

            <button type="submit" class="mt-4 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply selected debit(s)') }}</button>
        </form>
    </div>

    <script>
    (function () {
        const table = document.getElementById('apply-balance-table');
        const balanceDue = {{ (float) $bill->balanceDue() }};
        const currencySymbol = '{{ \App\Support\Money::symbol() }}';

        function fmt(n) {
            return currencySymbol + ' ' + (Math.round(n * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function recalc() {
            let total = 0;
            table.querySelectorAll('.apply-balance-checkbox:checked').forEach((cb) => {
                total += parseFloat(document.getElementById(cb.dataset.amountInput).value) || 0;
            });
            document.getElementById('apply-balance-selected-total').textContent = fmt(total);
            document.getElementById('apply-balance-left').textContent = fmt(Math.max(balanceDue - total, 0));
        }

        table.querySelectorAll('.apply-balance-checkbox').forEach((checkbox) => {
            checkbox.addEventListener('change', () => {
                const input = document.getElementById(checkbox.dataset.amountInput);
                input.disabled = ! checkbox.checked;
                if (checkbox.checked && (! input.value || parseFloat(input.value) <= 0)) {
                    input.value = checkbox.dataset.remaining;
                }
                recalc();
            });
        });

        table.querySelectorAll('.apply-balance-amount').forEach((input) => input.addEventListener('input', recalc));
    })();
    </script>
@endif

@if (! $bill->isFullyPaid() && $linkableVouchers->isNotEmpty())
    <div id="link-payment-panel" class="hidden bg-white rounded-xl border border-slate-100 p-6 mt-6 print:hidden">
        <h3 class="text-sm font-semibold text-slate-900 mb-1">{{ __('Link Existing Payment') }}</h3>
        <p class="text-xs text-slate-400 mb-4">{{ __('Payment vouchers already paid to :supplier but never linked to a bill — linking one here records this bill as paid without posting a second ledger entry; it was already posted once when the voucher itself was created. Only vouchers paid to this same supplier are shown.', ['supplier' => $bill->supplier->name]) }}</p>

        <input type="text" id="link-payment-search" placeholder="{{ __('Search by voucher number or date…') }}" class="w-full max-w-sm mb-3 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">

        <form method="POST" action="{{ route('app.bills.link-payment', $bill) }}">
            @csrf
            <div class="overflow-x-auto border border-slate-100 rounded-lg">
                <table class="w-full text-sm" id="link-payment-table">
                    <thead>
                        <tr class="text-left text-slate-500 border-b border-slate-100 bg-slate-50">
                            <th class="px-3 py-2 w-8"></th>
                            <th class="px-3 py-2 font-medium">{{ __('Date') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('Voucher No.') }}</th>
                            <th class="px-3 py-2 font-medium">{{ __('Supplier') }}</th>
                            <th class="px-3 py-2 font-medium text-end">{{ __('Total Amount') }}</th>
                            <th class="px-3 py-2 font-medium text-end">{{ __('Allocated') }}</th>
                            <th class="px-3 py-2 font-medium text-end">{{ __('Remaining') }}</th>
                            <th class="px-3 py-2 font-medium text-end w-36">{{ __('Apply amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($linkableVouchers as $voucher)
                            <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50" data-search="{{ mb_strtolower($voucher->voucher_number.' '.$voucher->date->format('Y-m-d')) }}">
                                <td class="px-3 py-2">
                                    <input type="checkbox" class="link-payment-checkbox" data-amount-input="link-payment-amount-{{ $voucher->id }}" data-remaining="{{ $voucher->remaining_amount }}">
                                </td>
                                <td class="px-3 py-2 text-slate-600">{{ $voucher->date->format('Y-m-d') }}</td>
                                <td class="px-3 py-2 font-medium text-slate-900">{{ $voucher->voucher_number }}</td>
                                <td class="px-3 py-2 text-slate-600">{{ $bill->supplier->name }}</td>
                                <td class="px-3 py-2 text-end">{{ \App\Support\Money::format($voucher->amount) }}</td>
                                <td class="px-3 py-2 text-end text-slate-400">{{ $voucher->allocated_amount > 0.004 ? \App\Support\Money::format($voucher->allocated_amount) : '—' }}</td>
                                <td class="px-3 py-2 text-end font-semibold text-slate-900">{{ \App\Support\Money::format($voucher->remaining_amount) }}</td>
                                <td class="px-3 py-2">
                                    <input type="number" step="0.01" min="0.01" max="{{ $voucher->remaining_amount }}"
                                        id="link-payment-amount-{{ $voucher->id }}" name="payments[{{ $voucher->id }}][amount]"
                                        value="{{ number_format($voucher->remaining_amount, 2, '.', '') }}" disabled
                                        class="link-payment-amount w-32 rounded-lg border border-slate-200 text-end text-sm focus:border-brand-500 focus:ring-brand-500 disabled:bg-slate-50 disabled:text-slate-400">
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-between gap-3 bg-slate-50 border border-slate-100 rounded-lg px-4 py-3 text-sm">
                <span class="text-slate-600">{{ __('Total Bill Amount') }}: <span class="font-semibold text-slate-900">{{ \App\Support\Money::format($bill->total) }}</span></span>
                <span class="text-slate-600">{{ __('Total Selected Payment') }}: <span id="link-payment-selected-total" class="font-semibold text-slate-900">{{ \App\Support\Money::format(0) }}</span></span>
                <span class="text-slate-600">{{ __('Remaining Balance to Pay') }}: <span id="link-payment-remaining-balance" class="font-semibold text-slate-900">{{ \App\Support\Money::format($bill->balanceDue()) }}</span></span>
            </div>

            @error('payments')<p class="text-xs text-red-600 mt-2">{{ $message }}</p>@enderror

            <button type="submit" class="mt-4 rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Link selected payment(s)') }}</button>
        </form>
    </div>

    <script>
    (function () {
        const table = document.getElementById('link-payment-table');
        const search = document.getElementById('link-payment-search');
        const balanceDue = {{ (float) $bill->balanceDue() }};
        const currencySymbol = '{{ \App\Support\Money::symbol() }}';

        function fmt(n) {
            return currencySymbol + ' ' + (Math.round(n * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function recalcTotals() {
            let total = 0;
            table.querySelectorAll('.link-payment-checkbox:checked').forEach((cb) => {
                const input = document.getElementById(cb.dataset.amountInput);
                total += parseFloat(input.value) || 0;
            });
            document.getElementById('link-payment-selected-total').textContent = fmt(total);
            document.getElementById('link-payment-remaining-balance').textContent = fmt(Math.max(balanceDue - total, 0));
        }

        table.querySelectorAll('.link-payment-checkbox').forEach((checkbox) => {
            checkbox.addEventListener('change', () => {
                const input = document.getElementById(checkbox.dataset.amountInput);
                input.disabled = ! checkbox.checked;
                if (checkbox.checked && (! input.value || parseFloat(input.value) <= 0)) {
                    input.value = checkbox.dataset.remaining;
                }
                recalcTotals();
            });
        });

        table.querySelectorAll('.link-payment-amount').forEach((input) => {
            input.addEventListener('input', recalcTotals);
        });

        search.addEventListener('input', () => {
            const q = search.value.trim().toLowerCase();
            table.querySelectorAll('tbody tr').forEach((row) => {
                row.style.display = (! q || row.dataset.search.includes(q)) ? '' : 'none';
            });
        });
    })();
    </script>
@endif

<div class="bg-white rounded-xl border border-slate-100 p-6 mt-6 print:hidden">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <h3 class="font-semibold text-slate-900">{{ __('Attachments') }}</h3>
        <button type="button" onclick="document.getElementById('attach-file-input').click()" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Attach file') }}</button>
        <form method="POST" action="{{ route('app.bills.attachments.store', $bill) }}" enctype="multipart/form-data" id="attach-file-form" class="hidden">
            @csrf
            <input type="file" name="file" id="attach-file-input" onchange="document.getElementById('attach-file-form').submit()">
        </form>
    </div>

    @if ($bill->attachments->isEmpty())
        <p class="text-sm text-slate-400">{{ __('No attachments') }}</p>
    @else
        <ul class="divide-y divide-slate-50">
            @foreach ($bill->attachments as $attachment)
                <li class="flex items-center justify-between py-2 text-sm">
                    <a href="{{ Storage::url($attachment->path) }}" target="_blank" class="text-brand-700 hover:underline">{{ $attachment->original_name }}</a>
                    <div class="flex items-center gap-3 text-slate-400">
                        <span>{{ $attachment->humanSize() }}</span>
                        <form method="POST" action="{{ route('app.bills.attachments.destroy', [$bill, $attachment]) }}" data-confirm="{{ __('Remove this attachment?') }}">
                            @csrf @method('DELETE')
                            <button type="submit" class="text-red-600 hover:underline">{{ __('Remove') }}</button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</div>
<div class="mt-4 rounded-2xl border border-slate-200/70 bg-white p-4 shadow-sm">
    <p class="mb-2 text-sm font-semibold text-slate-700">{{ __('Tags') }}</p>
    @include('partials.tags', ['model' => $bill])
</div>
@include('partials.document-comments', ['model' => $bill])
@include('partials.document-history', ['model' => $bill])
@endsection
