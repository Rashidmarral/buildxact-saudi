@extends('layouts.app')

@section('title', $invoice->invoice_number)

@section('content')
<div class="flex items-center justify-between mb-6 print:hidden">
    <div class="flex items-center gap-3">
        <h2 class="text-lg font-semibold text-slate-900">{{ $invoice->invoice_number }}</h2>
        @include('user.invoices.partials.status-badge', ['status' => $invoice->status, 'amountPaid' => $invoice->amount_paid])
        @if ($invoice->view_count > 0)
            <span class="inline-flex items-center gap-1.5 rounded-full bg-sky-50 px-2.5 py-1 text-xs font-semibold text-sky-700" title="{{ __('First opened :first, last opened :last', ['first' => $invoice->first_viewed_at?->format('Y-m-d H:i'), 'last' => $invoice->last_viewed_at?->format('Y-m-d H:i')]) }}">
                @include('partials.icon', ['name' => 'eye', 'class' => 'h-3.5 w-3.5'])
                {{ __('Viewed by customer') }} ({{ $invoice->view_count }})
            </span>
        @elseif (in_array($invoice->status, ['sent', 'partial', 'overdue', 'accepted'], true))
            <span class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-500">{{ __('Not opened yet') }}</span>
        @endif
        @if ($invoice->isZatcaLocked())
            <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700">
                @include('partials.icon', ['name' => 'shield', 'class' => 'h-3.5 w-3.5'])
                {{ __('ZATCA cleared — locked') }}
            </span>
        @elseif ($invoice->currency !== $invoice->company->currency)
            <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-700" title="{{ __('ZATCA e-invoicing sync only supports invoices in your base currency (:currency).', ['currency' => $invoice->company->currency]) }}">
                {{ __('ZATCA sync skipped — foreign currency') }}
            </span>
        @endif
    </div>
    <div class="flex items-center gap-3">
        @if ($invoice->status === 'draft')
            <form method="POST" action="{{ route('app.invoices.send', $invoice) }}">
                @csrf
                <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Mark as sent') }}</button>
            </form>
        @endif
        @if ($invoice->status === 'pending_approval' && auth()->user()->hasPermission('approvals'))
            <form method="POST" action="{{ route('app.invoices.approve', $invoice) }}">
                @csrf
                <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Approve') }}</button>
            </form>
            <button type="button" onclick="document.getElementById('invoice-reject-form').classList.toggle('hidden')" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Reject') }}</button>
        @endif
        {{-- Draft only: once sent, the ledger entry and any deducted stock
             are keyed off the invoice's current figures — editing a posted
             invoice would silently desync both from what the document then
             shows. Reject a pending-approval invoice back to draft to
             revise it, or cancel/credit-note a sent one instead. --}}
        @if ($invoice->status === 'draft')
            <a href="{{ route('app.invoices.edit', $invoice) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Edit') }}</a>
        @endif
        <form method="POST" action="{{ route('app.invoices.duplicate', $invoice) }}">
            @csrf
            <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Duplicate') }}</button>
        </form>
        @if (in_array($invoice->status, ['sent', 'partially_paid', 'paid', 'overdue']) && $invoice->remainingCreditableTotal() > 0.01)
            <a href="{{ route('app.credit-notes.create') }}?invoice_id={{ $invoice->id }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Issue credit note') }}</a>
        @endif
        @if (in_array($invoice->status, ['sent', 'partially_paid', 'paid', 'overdue']))
            <a href="{{ route('app.debit-notes.create') }}?invoice_id={{ $invoice->id }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Issue debit note') }}</a>
        @endif
        @if ($invoice->disputed_at)
            <form method="POST" action="{{ route('app.invoices.resolve-dispute', $invoice) }}">
                @csrf
                <button type="submit" class="rounded-lg border border-amber-200 px-4 py-2 text-sm font-semibold text-amber-700 hover:border-amber-300">{{ __('Resolve dispute') }}</button>
            </form>
        @elseif (in_array($invoice->status, ['sent', 'partially_paid', 'overdue'], true) && $invoice->balanceDue() > 0.01)
            <button type="button" onclick="document.getElementById('invoice-dispute-form').classList.toggle('hidden')" class="rounded-lg border border-amber-200 px-4 py-2 text-sm font-semibold text-amber-700 hover:border-amber-300">{{ __('Mark as disputed') }}</button>
        @endif
        @if (! in_array($invoice->status, ['draft', 'cancelled']) && ! $invoice->isZatcaLocked())
            <form method="POST" action="{{ route('app.invoices.cancel', $invoice) }}" data-confirm="{{ __('Cancel this invoice?') }}">
                @csrf
                <input type="text" name="reason" maxlength="255" placeholder="{{ __('Reason') }}@if (auth()->user()->company->require_void_reason) *@endif" @if (auth()->user()->company->require_void_reason) required @endif class="rounded-lg border border-slate-200 px-3 py-2 text-sm">
                <button type="submit" class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-600 hover:border-red-300">{{ __('Cancel invoice') }}</button>
            </form>
        @endif
        @if ($invoice->isZatcaLocked())
            <a href="{{ route('app.invoices.xml', $invoice) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download XML') }}</a>
        @elseif (auth()->user()->hasPermission('zatca') && $invoice->company->hasFeature('zatca_phase2') && $invoice->company->zatcaIntegrationMode() === \App\Models\Company::ZATCA_MODE_PHASE2)
            @php
                $zatcaBlockedReason = $invoice->zatcaSyncBlockedReason();
            @endphp
            @if (is_null($zatcaBlockedReason))
                <form method="POST" action="{{ route('app.zatca.sync.invoice', $invoice) }}">
                    @csrf
                    <button type="submit" class="rounded-lg border border-brand-200 bg-brand-50 px-4 py-2 text-sm font-semibold text-brand-700 hover:border-brand-300">{{ __('Sync with ZATCA') }}</button>
                </form>
            @elseif ($invoice->status !== 'draft' && $invoice->status !== 'cancelled')
                <span class="inline-flex items-center rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-400" title="{{ $zatcaBlockedReason }}">{{ __('ZATCA sync unavailable') }}</span>
            @endif
        @endif
        <a href="{{ route('app.invoices.pdf', $invoice) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Download PDF') }}</a>
        @if ($invoice->status !== 'draft')
            <button type="button" x-data="{ copied: false }" @click="navigator.clipboard.writeText('{{ route('public.invoices.show', ['id' => $invoice->id, 'token' => $invoice->public_token]) }}'); copied = true; setTimeout(() => copied = false, 2000)" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">
                <span x-show="!copied">{{ __('Copy payable link') }}</span>
                <span x-show="copied" style="display: none;">{{ __('Link copied!') }}</span>
            </button>
        @endif
        @if ($invoice->client?->email)
            <form method="POST" action="{{ route('app.invoices.email', $invoice) }}">
                @csrf
                <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Email to client') }}</button>
            </form>
            @include('user.partials.email-options', ['document' => $invoice, 'action' => route('app.invoices.email', $invoice)])
        @endif
        @if ($whatsappEnabled && ($invoice->client?->mobile || $invoice->client?->phone))
            <form method="POST" action="{{ route('app.invoices.whatsapp', $invoice) }}">
                @csrf
                <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Send via WhatsApp') }}</button>
            </form>
        @endif
        @if ($smsEnabled && ($invoice->client?->mobile || $invoice->client?->phone))
            <form method="POST" action="{{ route('app.invoices.sms', $invoice) }}">
                @csrf
                <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Send via SMS') }}</button>
            </form>
        @endif
        <button onclick="window.print()" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Print / PDF') }}</button>
    </div>
</div>

@if ($invoice->status === 'pending_approval' && auth()->user()->hasPermission('approvals'))
    <form id="invoice-reject-form" method="POST" action="{{ route('app.invoices.reject', $invoice) }}" class="hidden mb-6 max-w-md rounded-xl border border-red-100 bg-red-50 p-4 print:hidden">
        @csrf
        <label class="block text-xs font-medium text-red-700 mb-1">{{ __('Reason for rejection (optional)') }}</label>
        <textarea name="rejection_reason" rows="2" class="w-full rounded-lg border border-red-200 text-sm mb-3"></textarea>
        <button type="submit" class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">{{ __('Confirm rejection') }}</button>
    </form>
@endif
@if ($invoice->earlyDiscountAvailable())
    <div class="mb-6 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800 print:hidden flex flex-wrap items-center justify-between gap-3">
        <div>
            <span class="font-semibold">{{ __('Early-payment offer open until :date', ['date' => $invoice->earlyDiscountDeadline()->format('Y-m-d')]) }}</span>
            <span class="block text-xs text-emerald-700 mt-0.5">{{ $invoice->earlyDiscountTerms() }} {{ __('If the customer takes it, issue the credit note below, then record their reduced payment.') }}</span>
        </div>
        @if (auth()->user()->hasPermission('invoices'))
            <a href="{{ route('app.credit-notes.create', ['invoice_id' => $invoice->id, 'early_discount' => 1]) }}" class="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-700">{{ __('Create credit note for the discount') }}</a>
        @endif
    </div>
@endif
@if ($invoice->retentionOutstanding() > 0)
    <div class="mb-6 rounded-xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900 print:hidden">
        <span class="font-semibold">{{ __('Retention held: :amount', ['amount' => \App\Support\Money::format($invoice->retentionOutstanding())]) }}</span>
        {{ __('When the customer releases it, record a payment for that amount — it clears the retention account, not ordinary receivables.') }}
        <a href="{{ route('app.reports.retention') }}" class="font-semibold underline">{{ __('Retention register') }}</a>
    </div>
@endif
@if ($invoice->disputed_at)
    <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 print:hidden">
        <span class="font-semibold">{{ __('Disputed since :date', ['date' => $invoice->disputed_at->format('Y-m-d')]) }}:</span> {{ $invoice->dispute_reason }}
        <span class="block text-xs text-amber-700 mt-1">{{ __('Payment reminders and late fees are paused for this invoice until the dispute is resolved.') }}</span>
    </div>
@elseif (in_array($invoice->status, ['sent', 'partially_paid', 'overdue'], true) && $invoice->balanceDue() > 0.01)
    <form id="invoice-dispute-form" method="POST" action="{{ route('app.invoices.dispute', $invoice) }}" class="hidden mb-6 max-w-md rounded-xl border border-amber-100 bg-amber-50 p-4 print:hidden">
        @csrf
        <label class="block text-xs font-medium text-amber-800 mb-1">{{ __('What is the customer disputing?') }}</label>
        <textarea name="reason" rows="2" required maxlength="1000" class="w-full rounded-lg border border-amber-200 text-sm mb-3"></textarea>
        <button type="submit" class="rounded-lg bg-amber-600 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-700">{{ __('Mark as disputed') }}</button>
    </form>
@endif
@if ($invoice->status === 'draft' && $invoice->rejection_reason)
    <div class="mb-6 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700 print:hidden">
        <span class="font-semibold">{{ __('Rejection reason:') }}</span> {{ $invoice->rejection_reason }}
    </div>
@endif

@php
    $doc = [
        'type_label' => $invoice->type === 'simplified' ? __('Simplified tax invoice') : __('Standard tax invoice'),
        'type_label_ar' => $invoice->type === 'simplified' ? 'فاتورة ضريبية مبسّطة' : 'فاتورة ضريبية عادية',
        'number' => $invoice->invoice_number,
        'date_label' => __('Issued'),
        'date' => $invoice->issue_date,
        // Same instant ZatcaXmlGenerator uses for cbc:IssueTime — see
        // documents.print.pdf's own comment on $issuedDisplay.
        'issue_time' => $invoice->created_at,
        'date2_label' => __('Due'),
        'date2_label_ar' => 'الاستحقاق',
        'date2' => $invoice->due_date,
        'party_label' => __('Bill to'),
        'party_label_ar' => 'العميل',
        'party' => $invoice->partyForDocument(),
        'qr_code' => $invoice->qr_code,
        'zatca_status' => $invoice->zatcaInvoiceLogs()->whereIn('status', ['cleared', 'reported'])->latest('id')->value('status'),
        'payment_status' => $invoice->status,
        'payment_method' => \App\Models\InvoicePayment::methodLabel($invoice->invoicePayments->sortByDesc('id')->first()?->method),
        'lines' => $invoice->items,
        'currency' => $invoice->currency,
        'subtotal' => $invoice->subtotal,
        'discount_total' => $invoice->discount_total,
        'discount_percent' => $invoice->discount_type === 'percentage' ? $invoice->discount_value : null,
        'line_discount_total' => round((float) $invoice->items->sum(fn ($item) => $item->lineDiscountTotal()), 2),
        'vat_total' => $invoice->vat_total,
        'total' => $invoice->total,
        'extra_rows' => array_merge(
            array_values(array_filter([
                $invoice->currency !== $invoice->company->currency ? [
                    'label' => __(':currency equivalent (rate :rate)', ['currency' => $invoice->company->currency, 'rate' => rtrim(rtrim(number_format($invoice->exchange_rate, 6), '0'), '.')]),
                    'value' => round($invoice->total * $invoice->exchange_rate, 2),
                    'currency' => $invoice->company->currency,
                ] : null,
                $invoice->retention_amount > 0 ? [
                    'label' => __('Retention held').' ('.rtrim(rtrim(number_format($invoice->retention_rate, 2), '0'), '.').'%)',
                    'value' => $invoice->retention_amount,
                ] : null,
            ])),
            $invoice->advanceCreditExtraRows(),
            [
                ['label' => __('Paid'), 'value' => $invoice->amount_paid],
                \App\Support\Money::balanceRow($invoice->balanceDue()),
            ],
        ),
        'bank_account' => $invoice->bankAccount ?? $invoice->company->defaultBankAccount(),
        'salesperson' => $invoice->salesperson,
        'notes' => $invoice->notes,
        'customer_po' => $invoice->company->customer_po_enabled ? $invoice->customer_po : null,
    ];
@endphp
<div class="bg-white rounded-xl border border-slate-100 p-8 print:border-0 print:shadow-none">
    @include('documents.print.body', ['doc' => $doc, 'company' => $invoice->company, 'template' => $template])
</div>

<div class="mt-6 bg-white rounded-xl border border-slate-100 p-6 print:hidden">
    <h3 class="font-semibold text-slate-900 mb-4">{{ __('Payments') }}</h3>

    @if ($invoice->invoicePayments->isNotEmpty())
        <div x-data="{ editingPayment: null }">
        <table class="w-full text-sm mb-6">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="py-2">{{ __('Date') }}</th>
                    <th class="py-2">{{ __('Method') }}</th>
                    <th class="py-2">{{ __('Account') }}</th>
                    <th class="py-2">{{ __('Reference') }}</th>
                    <th class="py-2 text-end">{{ __('Amount') }}</th>
                    <th class="py-2"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($invoice->invoicePayments as $payment)
                    <tr class="border-b border-slate-50 last:border-0" x-show="editingPayment !== {{ $payment->id }}">
                        <td class="py-2">{{ $payment->paid_at->format('Y-m-d') }}</td>
                        <td class="py-2">{{ in_array($payment->method, ['customer_balance', 'contra'], true) ? \App\Models\InvoicePayment::methodLabel($payment->method) : ($payment->method ?: '—') }}</td>
                        <td class="py-2">{{ $payment->bankAccount?->name ?: '—' }}</td>
                        <td class="py-2">{{ $payment->reference ?: '—' }}</td>
                        <td class="py-2 text-end">{{ \App\Support\Money::format($payment->amount) }}</td>
                        <td class="py-2 text-end whitespace-nowrap">
                            @unless (in_array($payment->method, ['customer_balance', 'contra'], true))
                                <button type="button" @click="editingPayment = {{ $payment->id }}" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('Edit') }}</button>
                            @endunless
                            @unless ($payment->payment_transaction_id)
                                <form method="POST" action="{{ route('app.invoices.payments.destroy', [$invoice, $payment]) }}" class="inline" data-confirm="{{ __('Delete this payment? This cannot be undone.') }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="ms-2 text-xs font-semibold text-red-600 hover:underline">{{ __('Delete') }}</button>
                                </form>
                            @endunless
                        </td>
                    </tr>
                    <tr class="border-b border-slate-50 last:border-0 bg-slate-50" x-show="editingPayment === {{ $payment->id }}" x-cloak>
                        <td colspan="6" class="py-3">
                            <form method="POST" action="{{ route('app.invoices.payments.update', [$invoice, $payment]) }}" class="flex flex-wrap items-end gap-3">
                                @csrf
                                @method('PUT')
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-500">{{ __('Date') }}</label>
                                    <input type="date" name="paid_at" value="{{ $payment->paid_at->toDateString() }}" required class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-500">{{ __('Method') }}</label>
                                    <select name="method" class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                                        @foreach (['cash' => __('Cash'), 'bank_transfer' => __('Bank transfer'), 'card' => __('Card'), 'other' => __('Other')] as $value => $label)
                                            <option value="{{ $value }}" @selected($payment->method === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-500">{{ __('Received into') }}</label>
                                    <select name="bank_account_id" class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                                        <option value="">{{ __('Unspecified') }}</option>
                                        @foreach ($paymentBankAccounts as $account)
                                            <option value="{{ $account->id }}" @selected($payment->bank_account_id === $account->id)>{{ $account->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-500">{{ __('Reference') }}</label>
                                    <input type="text" name="reference" value="{{ $payment->reference }}" class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-500">{{ __('Amount') }}</label>
                                    <input type="number" step="0.01" min="0.01" name="amount" value="{{ $payment->amount }}" required class="mt-1 w-28 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                                </div>
                                <div>
                                    <label class="block text-[11px] font-medium text-slate-500">{{ __('Bank / card fee') }}</label>
                                    <input type="number" step="0.01" min="0" name="fee_amount" value="{{ (float) $payment->fee_amount > 0 ? $payment->fee_amount : '' }}" class="mt-1 w-24 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                                </div>
                                <button type="submit" class="rounded-lg bg-brand-600 px-3 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save changes') }}</button>
                                <button type="button" @click="editingPayment = null" class="text-sm font-medium text-slate-500 hover:underline">{{ __('Cancel') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        </div>
    @endif

    @if ($invoice->balanceDue() > 0)
        <form method="POST" action="{{ route('app.invoices.payments.store', $invoice) }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Amount') }}</label>
                <div class="mt-1 flex items-center gap-1">
                    @foreach ([20, 25, 50, 100] as $pct)
                        <button type="button" onclick="setPaymentPercent({{ $pct }})" class="rounded-md border border-slate-200 px-2 py-0.5 text-[11px] font-medium text-slate-600 hover:border-brand-300 hover:text-brand-700">{{ $pct }}%</button>
                    @endforeach
                    <input type="number" id="payment-custom-percent" placeholder="{{ __('Custom %') }}" step="0.01" min="0.01" max="100" oninput="setPaymentPercent(this.value)" class="w-16 rounded-md border border-slate-200 text-[11px] px-1.5 py-0.5 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <input type="number" step="0.01" min="0.01" max="{{ $invoice->balanceDue() }}" name="amount" id="payment-amount" value="{{ $invoice->balanceDue() }}" required class="mt-1 w-32 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Bank / card fee') }} <span class="text-slate-400">({{ __('optional') }})</span></label>
                <input type="number" step="0.01" min="0" name="fee_amount" value="{{ old('fee_amount') }}" class="mt-1 w-24 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Date') }}</label>
                <input type="date" name="paid_at" value="{{ now()->toDateString() }}" required class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Method') }}</label>
                <select name="method" class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <option value="cash">{{ __('Cash') }}</option>
                    <option value="bank_transfer">{{ __('Bank transfer') }}</option>
                    <option value="card">{{ __('Card') }}</option>
                    <option value="other">{{ __('Other') }}</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Received into') }}</label>
                <select name="bank_account_id" class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('Unspecified') }}</option>
                    @foreach ($paymentBankAccounts as $account)
                        <option value="{{ $account->id }}" @selected(old('bank_account_id') == $account->id)>{{ $account->name }}</option>
                    @endforeach
                </select>
                <p class="text-[11px] text-slate-400 mt-1">{{ __('Which account received this — shows the payment on that account\'s own statement and on Project Cash Flow.') }}</p>
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Reference') }}</label>
                <input type="text" name="reference" class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            </div>
            @if ($invoice->currency !== $invoice->company->currency)
                <div>
                    <label class="block text-xs font-medium text-slate-500">{{ __('Exchange rate today') }}</label>
                    <input type="number" step="0.000001" min="0.000001" name="exchange_rate" value="{{ $invoice->exchange_rate }}" class="mt-1 w-28 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <p class="text-[11px] text-slate-400 mt-1">{{ __('Defaults to the invoice\'s own rate — change it only if today\'s rate is different, to record the FX gain/loss.') }}</p>
                </div>
            @endif
            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Record payment') }}</button>
        </form>
        <p class="text-xs text-slate-400 mt-3">{{ __('Percentages apply to the invoice total and fill in the amount below — edit it directly for any other figure. Recording a payment sets this invoice\'s status to Partially paid or Paid automatically.') }}</p>
        <script>
            function setPaymentPercent(pct) {
                const total = {{ (float) $invoice->total }};
                const balanceDue = {{ (float) $invoice->balanceDue() }};
                const pctValue = parseFloat(pct) || 0;
                const amount = Math.min(balanceDue, Math.round(total * pctValue / 100 * 100) / 100);
                document.getElementById('payment-amount').value = amount > 0 ? amount.toFixed(2) : '';
            }
        </script>
    @endif
</div>

<div class="mt-6 bg-white rounded-xl border border-slate-100 p-6 print:hidden">
    <h3 class="font-semibold text-slate-900 mb-1">{{ __('Advance credits') }}</h3>
    <p class="text-xs text-slate-400 mb-4">{{ __('Credit part of an earlier advance payment against this invoice — shown on the printed invoice as "Less: ..." and reflected in the balance due. See Advance Credits to set up a new advance.') }}</p>

    @if ($invoice->advanceCreditApplications->isNotEmpty())
        <table class="w-full text-sm mb-4">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="py-2">{{ __('Portion') }}</th>
                    <th class="py-2">{{ __('Source invoice') }}</th>
                    <th class="py-2 text-end">{{ __('Amount applied') }}</th>
                    <th class="py-2"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($invoice->advanceCreditApplications as $application)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="py-2">{{ $application->portion->description }}</td>
                        <td class="py-2">{{ $application->portion->advanceCredit->sourceInvoice?->invoice_number ?: '—' }}</td>
                        <td class="py-2 text-end">{{ \App\Support\Money::format($application->total) }}</td>
                        <td class="py-2 text-end">
                            <form method="POST" action="{{ route('app.advance-credits.unapply', [$invoice, $application]) }}" data-confirm="{{ __('Remove this advance credit application?') }}">
                                @csrf @method('DELETE')
                                <button type="submit" class="text-xs font-semibold text-red-600 hover:underline">{{ __('Remove') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @include('user.invoices.partials.apply-customer-balance')
    @include('user.invoices.partials.apply-deposit')
    @include('user.invoices.partials.write-off')

    @if ($availableAdvancePortions->isNotEmpty() && $invoice->balanceDue() > 0)
        <form method="POST" action="{{ route('app.advance-credits.apply', $invoice) }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Advance portion') }}</label>
                <select name="advance_credit_portion_id" id="advance-portion-select" onchange="syncAdvanceAmount()" class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    @foreach ($availableAdvancePortions as $portion)
                        <option value="{{ $portion->id }}" data-remaining="{{ $portion->remainingTotal() }}">
                            {{ $portion->description }} — {{ __('Remaining') }}: {{ \App\Support\Money::format($portion->remainingTotal()) }}
                            @if ($portion->advanceCredit->sourceInvoice) ({{ $portion->advanceCredit->sourceInvoice->invoice_number }}) @endif
                        </option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Amount to apply') }}</label>
                <input type="number" step="0.01" min="0.01" name="amount" id="advance-amount" required class="mt-1 w-32 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            </div>
            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
        </form>
        <script>
            function syncAdvanceAmount() {
                const select = document.getElementById('advance-portion-select');
                const option = select.options[select.selectedIndex];
                const remaining = parseFloat(option?.dataset.remaining || 0);
                const balanceDue = {{ (float) $invoice->balanceDue() }};
                document.getElementById('advance-amount').value = Math.min(remaining, balanceDue).toFixed(2);
            }
            syncAdvanceAmount();
        </script>
    @elseif ($availableAdvancePortions->isEmpty())
        <p class="text-sm text-slate-400">{{ __('No advance credit is available for this client yet.') }} <a href="{{ route('app.advance-credits.create', ['client_id' => $invoice->client_id]) }}" class="text-brand-700 hover:underline">{{ __('Set one up') }}</a></p>
    @endif
</div>

<div class="mt-6 bg-white rounded-xl border border-slate-100 p-6 print:hidden">
    <h3 class="font-semibold text-slate-900 mb-1">{{ __('Prepayment credits') }}</h3>
    <p class="text-xs text-slate-400 mb-4">{{ __('Draw down a genuine ZATCA prepayment (386) invoice against this one — carries full PrepaidAmount/document-reference linkage to ZATCA, and can be split across several invoices. See Prepayment Invoices to issue a new advance.') }}</p>

    @if ($invoice->appliesPrepaymentInvoice)
        <p class="text-sm text-slate-600 mb-4">{{ __('This invoice fully settles') }} <a href="{{ route('app.prepayment-invoices.show', $invoice->appliesPrepaymentInvoice) }}" class="text-brand-700 hover:underline">{{ $invoice->appliesPrepaymentInvoice->prepayment_number }}</a> ({{ \App\Support\Money::format($invoice->appliesPrepaymentInvoice->total) }}).</p>
    @endif

    @if ($invoice->prepaymentInvoiceApplications->isNotEmpty())
        <table class="w-full text-sm mb-4">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="py-2">{{ __('Prepayment invoice') }}</th>
                    <th class="py-2 text-end">{{ __('Amount applied') }}</th>
                    <th class="py-2"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($invoice->prepaymentInvoiceApplications as $application)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="py-2"><a href="{{ route('app.prepayment-invoices.show', $application->prepaymentInvoice) }}" class="text-brand-700 hover:underline">{{ $application->prepaymentInvoice->prepayment_number }}</a></td>
                        <td class="py-2 text-end">{{ \App\Support\Money::format($application->total) }}</td>
                        <td class="py-2 text-end">
                            <form method="POST" action="{{ route('app.prepayment-invoices.unapply', [$invoice, $application]) }}" data-confirm="{{ __('Remove this prepayment application?') }}">
                                @csrf @method('DELETE')
                                <button type="submit" class="text-xs font-semibold text-red-600 hover:underline">{{ __('Remove') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($availablePrepaymentInvoices->isNotEmpty() && $invoice->balanceDue() > 0 && ! $invoice->appliesPrepaymentInvoice)
        <form method="POST" action="{{ route('app.prepayment-invoices.apply', $invoice) }}" class="flex flex-wrap items-end gap-3">
            @csrf
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Prepayment invoice') }}</label>
                <select name="prepayment_invoice_id" id="prepayment-select" onchange="syncPrepaymentAmount()" class="mt-1 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    @foreach ($availablePrepaymentInvoices as $prepayment)
                        <option value="{{ $prepayment->id }}" data-remaining="{{ $prepayment->remainingTotal() }}">
                            {{ $prepayment->prepayment_number }} — {{ __('Remaining') }}: {{ \App\Support\Money::format($prepayment->remainingTotal()) }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-500">{{ __('Amount to apply') }}</label>
                <input type="number" step="0.01" min="0.01" name="amount" id="prepayment-amount" required class="mt-1 w-32 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            </div>
            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Apply') }}</button>
        </form>
        <script>
            function syncPrepaymentAmount() {
                const select = document.getElementById('prepayment-select');
                const option = select.options[select.selectedIndex];
                const remaining = parseFloat(option?.dataset.remaining || 0);
                const balanceDue = {{ (float) $invoice->balanceDue() }};
                document.getElementById('prepayment-amount').value = Math.min(remaining, balanceDue).toFixed(2);
            }
            syncPrepaymentAmount();
        </script>
    @elseif ($availablePrepaymentInvoices->isEmpty() && ! $invoice->appliesPrepaymentInvoice)
        <p class="text-sm text-slate-400">{{ __('No prepayment invoice is available for this client yet.') }} <a href="{{ route('app.prepayment-invoices.create') }}" class="text-brand-700 hover:underline">{{ __('Issue one') }}</a></p>
    @endif
</div>

@if ($invoice->status !== 'cancelled')
    <div class="mt-6 bg-white rounded-xl border border-slate-100 p-6 print:hidden" x-data="{ editing: {{ $invoice->installments->isEmpty() ? 'true' : 'false' }} }">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <h3 class="font-semibold text-slate-900">{{ __('Payment schedule') }}</h3>
            @if ($invoice->installments->isNotEmpty())
                <div class="flex items-center gap-3 text-sm">
                    <button type="button" @click="editing = ! editing" class="font-semibold text-brand-700 hover:underline" x-text="editing ? '{{ __('Cancel') }}' : '{{ __('Edit schedule') }}'"></button>
                    <form method="POST" action="{{ route('app.invoices.installments.destroy', $invoice) }}" data-confirm="{{ __('Remove the payment schedule?') }}">
                        @csrf @method('DELETE')
                        <button type="submit" class="font-semibold text-red-600 hover:underline">{{ __('Remove') }}</button>
                    </form>
                </div>
            @endif
        </div>

        @if ($invoice->installments->isNotEmpty())
            <table class="w-full text-sm mb-2" x-show="! editing">
                <thead>
                    <tr class="text-left text-slate-500 border-b border-slate-100">
                        <th class="py-2">{{ __('Description') }}</th>
                        <th class="py-2">{{ __('Due date') }}</th>
                        <th class="py-2 text-end">{{ __('Amount') }}</th>
                        <th class="py-2 text-end">{{ __('Paid') }}</th>
                        <th class="py-2 text-end">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoice->installmentSchedule() as $row)
                        <tr class="border-b border-slate-50 last:border-0">
                            <td class="py-2">{{ $row->installment->description ?: __('Installment') }}</td>
                            <td class="py-2">{{ $row->installment->due_date->format('Y-m-d') }}</td>
                            <td class="py-2 text-end">{{ \App\Support\Money::format($row->installment->amount) }}</td>
                            <td class="py-2 text-end">{{ \App\Support\Money::format($row->paid_amount) }}</td>
                            <td class="py-2 text-end">
                                <span class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-semibold {{ $row->status === 'paid' ? 'bg-emerald-50 text-emerald-700' : ($row->status === 'partial' ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-500') }}">
                                    {{ $row->status === 'paid' ? __('Paid') : ($row->status === 'partial' ? __('Partial') : __('Pending')) }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p class="text-sm text-slate-500 mb-4" x-show="! editing">{{ __('No payment schedule set — the full balance is due as usual.') }}</p>
        @endif

        <div x-show="editing" x-cloak>
            <p class="text-sm text-slate-500 mb-3">{{ __('Split the invoice total (:total) into a deposit/balance or a series of scheduled payments. The amounts must add up to the total.', ['total' => \App\Support\Money::format($invoice->total)]) }}</p>
            <form method="POST" action="{{ route('app.invoices.installments.store', $invoice) }}" id="installments-form">
                @csrf
                <table class="w-full text-sm mb-3">
                    <thead>
                        <tr class="text-left text-slate-500 border-b border-slate-100">
                            <th class="py-2 pe-3">{{ __('Description') }}</th>
                            <th class="py-2 pe-3 w-40">{{ __('Due date') }}</th>
                            <th class="py-2 pe-3 w-32">{{ __('Amount') }}</th>
                            <th class="py-2 w-8"></th>
                        </tr>
                    </thead>
                    <tbody id="installments-body"></tbody>
                </table>
                <button type="button" id="add-installment-row" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Add row') }}</button>
                <div class="mt-3 flex items-center justify-between">
                    <p class="text-sm" id="installments-sum-check"></p>
                    <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save schedule') }}</button>
                </div>
            </form>
        </div>
    </div>

    <script>
    (function () {
        const body = document.getElementById('installments-body');
        if (! body) return;

        const CURRENCY_SYMBOL = '{{ \App\Support\Money::symbol() }}';
        const INVOICE_TOTAL = {{ (float) $invoice->total }};
        const EXISTING = {!! \Illuminate\Support\Js::from($invoice->installments->map(fn ($i) => ['description' => $i->description, 'due_date' => $i->due_date->format('Y-m-d'), 'amount' => (float) $i->amount])->values()) !!};
        let rowIndex = 0;

        // Security audit (forms pass): an installment's description is
        // free-text a user chose (InvoiceController::validated() only
        // caps it at 255 chars, no HTML stripping) — interpolating it
        // unescaped into innerHTML let a saved description like
        // `"><img src=x onerror=...>` execute as soon as any user with
        // access to this invoice opened the page, since EXISTING.forEach
        // (addRow) below runs unconditionally on load.
        function escapeHtml(value) {
            return String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        }

        function addRow(data) {
            data = data || { description: '', due_date: '', amount: '' };
            const i = rowIndex++;
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="py-2 pe-3"><input type="text" name="installments[${i}][description]" value="${escapeHtml(data.description || '')}" placeholder="{{ __('e.g. Deposit') }}" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
                <td class="py-2 pe-3"><input type="date" name="installments[${i}][due_date]" value="${data.due_date}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
                <td class="py-2 pe-3"><input type="number" step="0.01" min="0.01" name="installments[${i}][amount]" data-role="amount" value="${data.amount}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
                <td class="py-2"><button type="button" data-role="remove" class="text-slate-400 hover:text-red-600">&times;</button></td>
            `;
            body.appendChild(tr);
        }

        function checkSum() {
            const sum = [...body.querySelectorAll('[data-role="amount"]')].reduce((s, el) => s + (parseFloat(el.value) || 0), 0);
            const el = document.getElementById('installments-sum-check');
            const diff = Math.round((sum - INVOICE_TOTAL) * 100) / 100;
            el.textContent = CURRENCY_SYMBOL + ' ' + sum.toFixed(2) + ' / ' + CURRENCY_SYMBOL + ' ' + INVOICE_TOTAL.toFixed(2);
            el.className = 'text-sm ' + (Math.abs(diff) < 0.01 ? 'text-emerald-600' : 'text-red-600');
        }

        body.addEventListener('input', checkSum);
        body.addEventListener('click', (e) => {
            if (e.target.closest('[data-role="remove"]')) {
                e.target.closest('tr').remove();
                checkSum();
            }
        });
        document.getElementById('add-installment-row').addEventListener('click', () => { addRow(); checkSum(); });

        if (EXISTING.length) {
            EXISTING.forEach(addRow);
        } else {
            addRow({ description: '{{ __('Deposit') }}', due_date: '{{ now()->toDateString() }}', amount: (INVOICE_TOTAL / 2).toFixed(2) });
            addRow({ description: '{{ __('Balance') }}', due_date: '{{ now()->addDays(30)->toDateString() }}', amount: (INVOICE_TOTAL / 2).toFixed(2) });
        }
        checkSum();
    })();
    </script>
@endif

<div class="mt-6 bg-white rounded-xl border border-slate-100 p-6 print:hidden">
    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <h3 class="font-semibold text-slate-900">{{ __('Attachments') }}</h3>
        <button type="button" onclick="document.getElementById('attach-file-input').click()" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Attach file') }}</button>
        <form method="POST" action="{{ route('app.invoices.attachments.store', $invoice) }}" enctype="multipart/form-data" id="attach-file-form" class="hidden">
            @csrf
            <input type="file" name="file" id="attach-file-input" onchange="document.getElementById('attach-file-form').submit()">
        </form>
    </div>

    @if ($invoice->attachments->isEmpty())
        <p class="text-sm text-slate-400">{{ __('No attachments') }}</p>
    @else
        <ul class="divide-y divide-slate-50">
            @foreach ($invoice->attachments as $attachment)
                <li class="flex items-center justify-between py-2 text-sm">
                    <a href="{{ Storage::url($attachment->path) }}" target="_blank" class="text-brand-700 hover:underline">{{ $attachment->original_name }}</a>
                    <div class="flex items-center gap-3 text-slate-400">
                        <span>{{ $attachment->humanSize() }}</span>
                        <form method="POST" action="{{ route('app.invoices.attachments.destroy', [$invoice, $attachment]) }}" data-confirm="{{ __('Remove this attachment?') }}">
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
    @include('partials.tags', ['model' => $invoice])
</div>
@include('partials.document-comments', ['model' => $invoice])
@include('partials.document-history', ['model' => $invoice])
@endsection
