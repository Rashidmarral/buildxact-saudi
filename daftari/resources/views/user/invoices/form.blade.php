@extends('layouts.app')

@section('title', $invoice->exists ? __('Edit Invoice') : __('New Invoice'))

@section('content')
@php
$existingItems = $invoice->exists ? $invoice->items()->orderBy('sort_order')->get() : collect();
$company = auth()->user()->company;
$showLineDiscounts = $company->allowsLineDiscounts($invoice->exists ? $invoice : null);
$presetTermsDays = [0, 15, 30, 45, 60];
$initialTermsDays = $invoice->exists && $invoice->issue_date && $invoice->due_date
    ? (int) $invoice->issue_date->diffInDays($invoice->due_date)
    : ($defaultPaymentTermsDays ?? 30);
$initialTermsPreset = in_array($initialTermsDays, $presetTermsDays, true) ? (string) $initialTermsDays : 'custom';
@endphp

<div class="mb-6 flex flex-wrap items-center justify-between gap-4">
    <div class="flex items-center gap-3">
        <a href="{{ route('app.invoices.index') }}" title="{{ __('Back') }}" class="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-500 shadow-sm transition hover:border-slate-300 hover:text-slate-700">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5 rtl:rotate-180"><path fill-rule="evenodd" d="M17 10a.75.75 0 0 1-.75.75H5.612l4.158 3.96a.75.75 0 1 1-1.04 1.08l-5.5-5.25a.75.75 0 0 1 0-1.08l5.5-5.25a.75.75 0 1 1 1.04 1.08L5.612 9.25H16.25A.75.75 0 0 1 17 10Z" clip-rule="evenodd"/></svg>
        </a>
        <div>
            <h1 class="text-2xl font-bold tracking-tight text-slate-900">{{ $invoice->exists ? __('Edit invoice') : __('Create invoice') }}@if ($invoice->exists && $invoice->invoice_number) <span class="ms-1 rounded-lg bg-slate-100 px-2 py-0.5 align-middle text-sm font-semibold text-slate-600">{{ $invoice->invoice_number }}</span>@endif</h1>
            <p class="mt-0.5 text-sm text-slate-500">{{ __('Manage invoices and track who owes you') }}</p>
        </div>
    </div>
    <div class="flex items-center gap-2">
        <button type="button" id="preview-btn" class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M10 12.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z"/><path fill-rule="evenodd" d="M.664 10.59a1.651 1.651 0 0 1 0-1.186A10.004 10.004 0 0 1 10 3c4.257 0 7.893 2.66 9.336 6.41.147.381.146.804 0 1.186A10.004 10.004 0 0 1 10 17c-4.257 0-7.893-2.66-9.336-6.41ZM14 10a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" clip-rule="evenodd"/></svg>
            {{ __('Preview') }}
        </button>
        <div class="relative">
            <div class="flex shadow-sm">
                <button type="submit" form="invoice-form" name="send_immediately" value="0" class="rounded-s-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save as draft') }}</button>
                <button type="button" id="save-menu-toggle" class="rounded-e-lg border-s border-brand-700 bg-brand-600 px-2.5 text-white hover:bg-brand-700">▾</button>
            </div>
            <div id="save-menu" class="absolute end-0 z-20 mt-1 hidden w-48 rounded-xl border border-slate-200 bg-white p-1 shadow-lg">
                <button type="submit" form="invoice-form" name="send_immediately" value="1" class="block w-full rounded-lg px-4 py-2 text-start text-sm text-slate-700 hover:bg-slate-50">{{ __('Save & send') }}</button>
            </div>
        </div>
    </div>
</div>

<form method="POST" action="{{ $invoice->exists ? route('app.invoices.update', $invoice) : route('app.invoices.store') }}" id="invoice-form" class="space-y-6">
    @csrf
    @if ($invoice->exists) @method('PUT') @endif

    <div class="bg-white rounded-2xl border border-slate-200/70 shadow-sm p-6 flex items-start justify-between gap-6">
        <div class="space-y-2 text-sm">
            @unless ($invoice->exists)
                <p class="text-slate-500">{{ __('Invoice number') }}: <span class="font-semibold text-slate-800">{{ $nextNumberPreview }}</span></p>
            @endunless
        </div>
        <div class="flex items-center gap-3">
            @if ($company->logo_path)
                <img src="{{ Storage::url($company->logo_path) }}" alt="{{ $company->name }}" class="h-12 w-12 rounded-lg object-cover border border-slate-100">
            @else
                <a href="{{ route('app.settings.index') }}" class="h-12 w-12 shrink-0 rounded-lg border border-dashed border-slate-200 flex items-center justify-center text-slate-300 text-xs text-center hover:border-brand-300">{{ __('+ Logo') }}</a>
            @endif
            <div>
                <p class="font-semibold text-slate-900">{{ $company->name }}</p>
                @if ($company->vat_number)<p class="text-xs text-slate-400">{{ __('Tax ID') }}: {{ $company->vat_number }}</p>@endif
            </div>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/70 shadow-sm p-6">
        <h2 class="font-semibold text-slate-900 mb-4 flex items-center gap-2">
            <span class="inline-flex h-6 w-6 items-center justify-center rounded-md bg-brand-50 text-brand-600">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path d="M4 4a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4Zm3 2a1 1 0 0 0 0 2h6a1 1 0 1 0 0-2H7Zm0 4a1 1 0 0 0 0 2h6a1 1 0 1 0 0-2H7Zm0 4a1 1 0 1 0 0 2h3a1 1 0 1 0 0-2H7Z"/></svg>
            </span>
            {{ __('Invoice details') }}
        </h2>
        <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-5">
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Client') }}</label>
            <select name="client_id" id="pv-client" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('Select a client') }}</option>
                @foreach ($clients as $client)
                    <option value="{{ $client->id }}" data-terms-days="{{ $client->payment_terms_days }}" data-vat-registered="{{ $client->is_vat_registered ? '1' : '0' }}" data-default-vat="{{ $client->default_vat_rate }}"@if ($client->alert_note) data-alert="{{ $client->alert_note }}"@endif @if (auth()->user()->company->client_default_discount_enabled) data-default-discount="{{ $client->default_discount_percent }}"@endif @selected(old('client_id', $invoice->client_id) == $client->id)>{{ $client->display_name }}</option>
                @endforeach
            </select>
            @include('user.partials.client-alert')
            @include('user.partials.quick-add-client')
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Type') }}</label>
            <select name="type" id="pv-type" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="standard" @selected(old('type', $invoice->type ?? 'standard') === 'standard')>{{ __('Standard (B2B)') }}</option>
                <option value="simplified" @selected(old('type', $invoice->type ?? 'standard') === 'simplified')>{{ __('Simplified (B2C)') }}</option>
            </select>
            <p class="mt-1 text-xs text-slate-400">{{ __('Follows the selected client\'s VAT registration by default — change it any time.') }}</p>
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Issue date') }}</label>
            <input type="date" name="issue_date" id="pv-issue-date" value="{{ old('issue_date', optional($invoice->issue_date)->format('Y-m-d')) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        @if ($company->show_payment_terms)
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Payment terms') }}</label>
            <select id="payment-terms" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="0" @selected($initialTermsPreset === '0')>{{ __('Due on receipt') }}</option>
                <option value="15" @selected($initialTermsPreset === '15')>{{ __('Net 15') }}</option>
                <option value="30" @selected($initialTermsPreset === '30')>{{ __('Net 30') }}</option>
                <option value="45" @selected($initialTermsPreset === '45')>{{ __('Net 45') }}</option>
                <option value="60" @selected($initialTermsPreset === '60')>{{ __('Net 60') }}</option>
                <option value="custom" @selected($initialTermsPreset === 'custom')>{{ __('Custom') }}</option>
            </select>
        </div>
        @else
            <input type="hidden" id="payment-terms" value="{{ $initialTermsPreset }}">
        @endif
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Due date') }}</label>
            <input type="date" name="due_date" id="due-date" value="{{ old('due_date', optional($invoice->due_date)->format('Y-m-d')) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-sm font-medium text-slate-700">{{ __('Currency') }}</label>
            <select name="currency" id="currency" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                @foreach ($currencies as $code => $label)
                    <option value="{{ $code }}" data-base="{{ $code === $company->currency ? '1' : '0' }}" @selected(old('currency', $invoice->currency ?? $company->currency) === $code)>{{ __($label) }}</option>
                @endforeach
            </select>
        </div>
        <div id="exchange-rate-wrap" class="{{ old('currency', $invoice->currency ?? $company->currency) === $company->currency ? 'hidden' : '' }}">
            <label class="block text-sm font-medium text-slate-700">{{ __('Exchange rate (to :currency)', ['currency' => $company->currency]) }}</label>
            <input type="number" step="0.000001" min="0.000001" name="exchange_rate" id="exchange_rate" value="{{ old('exchange_rate', $invoice->exchange_rate ?? 1) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            <p class="text-xs text-slate-400 mt-1">{{ __('Amounts below stay in the selected currency. Your ledger converts them to :currency using this rate.', ['currency' => $company->currency]) }}</p>
        </div>
        @if ($salespersons->isNotEmpty())
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Salesperson (optional)') }}</label>
                <select name="salesperson_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($salespersons as $salesperson)
                        <option value="{{ $salesperson->id }}" @selected(old('salesperson_id', $invoice->salesperson_id) == $salesperson->id)>{{ $salesperson->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @if ($projects->isNotEmpty())
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Project (optional)') }}</label>
                <select name="project_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($projects as $project)
                        <option value="{{ $project->id }}" @selected(old('project_id', $invoice->project_id) == $project->id)>{{ $project->code }} - {{ $project->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @php $__cc = \App\Support\CostCentreChoice::currentFor('invoice', $invoice->id); @endphp
        @include('user.partials.cost-centre-select', ['selected' => $__cc['id'], 'split' => $__cc['split']])
        </div>
    </div>

    <div class="rounded-2xl border border-slate-200/70 bg-white shadow-sm">
        @include('user.partials.document-form.lines-header', ['warehouses' => $warehouses, 'selectedWarehouseId' => $invoice->warehouse_id])
        @include('user.partials.document-form.lines-table', ['showLineDiscounts' => $showLineDiscounts, 'showCostPrice' => false])

        <div class="flex flex-col justify-between gap-6 rounded-b-2xl border-t border-slate-100 bg-slate-50/40 px-6 py-6 sm:flex-row">
            <div class="w-full max-w-xs">
                <h3 class="text-xs font-semibold uppercase text-slate-500 mb-2">{{ __('Bank details') }}</h3>
                <select name="bank_account_id" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('None') }}</option>
                    @foreach ($bankAccounts as $account)
                        <option value="{{ $account->id }}" @selected(old('bank_account_id', $invoice->bank_account_id) == $account->id)>{{ $account->name }}</option>
                    @endforeach
                </select>

                @unless ($invoice->exists)
                    @if ($availablePrepaymentInvoices->isNotEmpty())
                        <h3 class="text-xs font-semibold uppercase text-slate-500 mt-6 mb-2">{{ __('Prepayment') }}</h3>
                        <label class="block text-xs font-medium text-slate-500">{{ __('Apply a prepayment invoice') }}</label>
                        <select name="applies_prepayment_invoice_id" id="applies-prepayment-invoice" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('None') }}</option>
                            @foreach ($availablePrepaymentInvoices as $prepayment)
                                <option value="{{ $prepayment->id }}" data-client-id="{{ $prepayment->client_id }}" @selected((string) old('applies_prepayment_invoice_id') === (string) $prepayment->id)>{{ $prepayment->prepayment_number }} — {{ $prepayment->client->display_name ?? $prepayment->client->name }} — {{ \App\Support\Money::format($prepayment->total) }}</option>
                            @endforeach
                        </select>
                        <p class="text-[11px] text-slate-400 mt-1">{{ __('Reports the advance already taxed on that invoice as PrepaidAmount to ZATCA, reducing what this invoice still shows as payable.') }}</p>
                        <script>
                        (function () {
                            var clientSelect = document.getElementById('pv-client');
                            var prepaymentSelect = document.getElementById('applies-prepayment-invoice');
                            if (! clientSelect || ! prepaymentSelect) { return; }

                            function filterByClient() {
                                var clientId = clientSelect.value;
                                Array.from(prepaymentSelect.options).forEach(function (option) {
                                    if (! option.value) { return; }
                                    var matches = option.dataset.clientId === clientId;
                                    option.hidden = clientId !== '' && ! matches;
                                    if (option.hidden && option.selected) { prepaymentSelect.value = ''; }
                                });
                            }

                            clientSelect.addEventListener('change', filterByClient);
                            filterByClient();
                        })();
                        </script>
                    @endif

                    {{-- Only on create: editing an existing invoice has its
                         own dedicated Record Payment form (and a separate,
                         purely cosmetic payment-status override) on the
                         invoice's own page — re-exposing a payment-status
                         picker here would risk double-recording a payment
                         or fighting with those. --}}
                    <h3 class="text-xs font-semibold uppercase text-slate-500 mt-6 mb-2">{{ __('Payment') }}</h3>
                    <label class="block text-xs font-medium text-slate-500">{{ __('Payment mode') }}</label>
                    <select name="payment_mode" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('Not specified') }}</option>
                        <option value="cash" @selected(old('payment_mode') === 'cash')>{{ __('Cash') }}</option>
                        <option value="bank_transfer" @selected(old('payment_mode') === 'bank_transfer')>{{ __('Bank transfer') }}</option>
                        <option value="card" @selected(old('payment_mode') === 'card')>{{ __('Card') }}</option>
                        <option value="other" @selected(old('payment_mode') === 'other')>{{ __('Other') }}</option>
                    </select>

                    <label class="block text-xs font-medium text-slate-500 mt-3">{{ __('Payment status') }}</label>
                    <select name="payment_status" id="payment-status" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <option value="unpaid" @selected(old('payment_status', 'unpaid') === 'unpaid')>{{ __('Unpaid') }}</option>
                        <option value="paid" @selected(old('payment_status') === 'paid')>{{ __('Paid') }}</option>
                        <option value="partially_paid" @selected(old('payment_status') === 'partially_paid')>{{ __('Partially paid') }}</option>
                    </select>
                    <div id="amount-paid-wrap" class="mt-2 {{ old('payment_status') === 'partially_paid' ? '' : 'hidden' }}">
                        <label class="block text-xs font-medium text-slate-500">{{ __('Amount paid') }}</label>
                        <input type="number" step="0.01" min="0.01" name="amount_paid" id="amount-paid" value="{{ old('amount_paid') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <p class="text-[11px] text-slate-400 mt-1">{{ __('Marking this Paid or Partially paid records a real payment and sends the invoice immediately.') }}</p>
                @endunless

                <h3 class="text-xs font-semibold uppercase text-slate-500 mt-6 mb-2">{{ __('Stamp') }}</h3>
                @if ($company->stamp_path)
                    <img src="{{ Storage::url($company->stamp_path) }}" alt="{{ __('Company stamp') }}" class="h-16 w-16 rounded-lg object-cover border border-slate-200">
                @else
                    <a href="{{ route('app.settings.index') }}" class="inline-flex h-16 w-16 rounded-lg border border-dashed border-slate-200 items-center justify-center text-slate-300 text-xs text-center hover:border-brand-300">{{ __('+ Stamp') }}</a>
                @endif
            </div>
            <div class="w-full max-w-sm space-y-3 rounded-2xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
                @include('user.partials.document-form.totals-rows', ['doc' => $invoice])
                <div id="retention-row" class="hidden flex justify-between text-slate-500"><span>{{ __('Retention held') }}</span><span id="summary-retention">{{ \App\Support\Money::format(0) }}</span></div>
                <button type="button" id="add-retention-btn" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('+ Add retention') }}</button>
                <div id="retention-input-wrap" class="hidden flex items-center justify-between text-slate-500">
                    <span>{{ __('Retention %') }}</span>
                    <input type="number" step="0.01" min="0" max="100" name="retention_rate" id="retention_rate" value="{{ old('retention_rate', $invoice->retention_rate ?? 0) }}" class="w-28 rounded-lg border border-slate-200 bg-white text-end focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200/70 shadow-sm p-6">
        @if (auth()->user()->company->customer_po_enabled)
        <label class="block text-sm font-medium text-slate-700">{{ __('Customer PO number') }}</label>
        <input type="text" name="customer_po" maxlength="100" value="{{ old('customer_po', $invoice->customer_po) }}" placeholder="{{ __('Optional — printed on the invoice') }}" class="mt-1 mb-4 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 sm:max-w-sm">
        @endif
        @if (auth()->user()->company->early_payment_discount_enabled)
        @php $ec = auth()->user()->company; @endphp
        <label class="block text-sm font-medium text-slate-700">{{ __('Early-payment discount') }}</label>
        <div class="mt-1 mb-4 flex flex-wrap items-center gap-2 text-sm text-slate-600">
            <input type="number" step="0.01" min="0" max="50" name="early_discount_percent" value="{{ old('early_discount_percent', $invoice->exists ? $invoice->early_discount_percent : $ec->early_discount_percent) }}" class="w-24 rounded-lg border border-slate-200" placeholder="%">
            % {{ __('if paid within') }}
            <input type="number" min="1" max="365" name="early_discount_days" value="{{ old('early_discount_days', $invoice->exists ? $invoice->early_discount_days : $ec->early_discount_days) }}" class="w-24 rounded-lg border border-slate-200" placeholder="{{ __('days') }}">
            {{ __('days of the issue date') }}
            <span class="text-xs text-slate-400">{{ __('Leave empty for no offer.') }}</span>
        </div>
        @endif
        <label class="block text-sm font-medium text-slate-700">{{ __('Notes') }}</label>
        @include('user.partials.text-snippet-picker')
        <textarea name="notes" id="pv-notes" rows="3" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $invoice->notes) }}</textarea>
    </div>

    @if ($invoice->exists)
        <p class="text-xs text-slate-400">{{ __('Manage attachments from the invoice page after saving.') }}</p>
    @else
        <p class="text-xs text-slate-400">{{ __('Attachments can be added once the invoice is saved.') }}</p>
    @endif
    @include('user.partials.document-form.action-bar', ['cancelRoute' => route('app.invoices.index'), 'sendLabel' => __('Save & send')])
</form>

@php
    $catalogJson = \Illuminate\Support\Js::from($items->map(function ($i) {
        return [
            'id' => $i->id,
            'name' => $i->display_name,
            'name_ar' => $i->name_ar,
            'sku' => $i->sku,
            'unit_price' => (float) $i->unit_price,
            'vat_rate' => (float) $i->vat_rate,
            'barcode' => $i->barcode,
            'units' => collect($i->baseUnit ? [['id' => $i->baseUnit->id, 'label' => $i->baseUnit->label(), 'price' => (float) $i->unit_price]] : [])
                ->merge($i->itemUnits->map(fn ($iu) => ['id' => $iu->unit_id, 'label' => $iu->unit?->label(), 'price' => (float) $i->priceForUnit($iu->unit_id)]))
                ->values(),
        ];
    })->values());
    $existingJson = \Illuminate\Support\Js::from($existingItems->map(function ($i) {
        return ['item_id' => $i->item_id, 'unit_id' => $i->unit_id, 'description' => $i->description, 'quantity' => (float) $i->quantity, 'unit_price' => \App\Support\LineDiscount::formPrice($i), 'discount_type' => $i->discount_type, 'discount_value' => $i->discount_value !== null ? (float) $i->discount_value : null, 'vat_rate' => (float) $i->vat_rate];
    })->values());
    $unitsJson = \Illuminate\Support\Js::from($units->map(fn ($u) => ['id' => $u->id, 'label' => $u->label()])->values());
@endphp

<dialog id="preview-modal" class="rounded-2xl border border-slate-100 p-0 w-full max-w-2xl backdrop:bg-slate-900/40">
    <div class="p-6">
        <div class="flex items-start justify-between mb-4">
            <h3 class="text-lg font-bold text-slate-900">{{ __('Invoice preview') }}</h3>
            <button type="button" onclick="document.getElementById('preview-modal').close()" class="text-slate-400 hover:text-slate-600">✕</button>
        </div>
        <div class="flex justify-between items-start">
            <div>
                <h2 class="text-xl font-bold text-slate-900">{{ $company->name }}</h2>
                @if ($company->vat_number)<p class="text-sm text-slate-500">{{ __('VAT') }}: {{ $company->vat_number }}</p>@endif
            </div>
            <div class="text-end text-sm text-slate-500">
                <p id="preview-date"></p>
            </div>
        </div>
        <p class="mt-4 text-sm text-slate-500">{{ __('Client') }}: <span id="preview-client" class="font-medium text-slate-800"></span></p>
        <table class="w-full text-sm mt-4">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-200">
                    <th class="py-2">{{ __('Description') }}</th>
                    <th class="py-2 text-end">{{ __('Qty') }}</th>
                    <th class="py-2 text-end">{{ __('Unit price') }}</th>
                    <th class="py-2 text-end">{{ __('Total') }}</th>
                </tr>
            </thead>
            <tbody id="preview-items"></tbody>
        </table>
        <div class="mt-4 flex justify-end">
            <div class="w-full max-w-xs space-y-1 text-sm">
                <div id="preview-totals" class="space-y-1"></div>
            </div>
        </div>
        <p id="preview-notes" class="mt-4 text-sm text-slate-500"></p>
    </div>
</dialog>

<script>
const CATALOG = {!! $catalogJson !!};
const ALL_UNITS = {!! $unitsJson !!};
const EXISTING = {!! $existingJson !!};

const tbody = document.getElementById('items-body');
let rowIndex = 0;

// Drag-and-drop line reordering: dragging only starts from the grip
// handle (never from an input/select inside the row, so text selection
// and normal field interaction stay untouched), then moves the whole
// <tr> to wherever the pointer is over another row. Input `name`
// attributes keep their original items[N] index after a move — the
// server re-ranks sort_order from submission order, not that index.
let draggedRow = null;

tbody.addEventListener('dragstart', (e) => {
    const handle = e.target.closest('[data-role="drag-handle"]');
    if (!handle) return;
    draggedRow = handle.closest('tr');
    draggedRow.classList.add('opacity-40');
    e.dataTransfer.effectAllowed = 'move';
});

tbody.addEventListener('dragend', () => {
    if (draggedRow) draggedRow.classList.remove('opacity-40');
    draggedRow = null;
});

tbody.addEventListener('dragover', (e) => {
    if (!draggedRow) return;
    e.preventDefault();
    const targetRow = e.target.closest('tr');
    if (!targetRow || targetRow === draggedRow) return;
    const rect = targetRow.getBoundingClientRect();
    const before = (e.clientY - rect.top) / rect.height < 0.5;
    tbody.insertBefore(draggedRow, before ? targetRow : targetRow.nextSibling);
});

let CURRENCY_SYMBOL = '{{ \App\Support\Money::symbol() }}';
function fmt(n) {
    return CURRENCY_SYMBOL + ' ' + (Math.round(n * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

@include('user.partials.item-picker', ['priceMap' => \App\Models\PriceList::clientPriceMap(), 'breakMap' => \App\Models\PriceList::clientBreakMap()])

@include('user.partials.client-price-hint')
@include('user.partials.document-form.line-engine', ['showLineDiscounts' => $showLineDiscounts, 'showCostPrice' => false, 'defaultVat' => \App\Models\TaxRate::defaultRate(auth()->user()->company_id)])

function populateUnitOptions(tr, itemId, selectedUnitId) {
    const unitSelect = tr.querySelector('[data-role="unit"]');
    const catalogItem = CATALOG.find(c => String(c.id) === String(itemId));

    if (catalogItem) {
        // The dropdown must always offer every unit the company has
        // configured (PCS, KG, HRS, ...), not just the handful this one
        // item happens to have a price override for — picking a catalog
        // item used to narrow the list down to its own units alone,
        // silently hiding the rest. A unit the item does have its own
        // price for (its base unit, or one from Item Units) still gets
        // that price auto-filled on selection; any other company unit is
        // still fully selectable, just with no price pre-filled.
        const priceByUnit = new Map(catalogItem.units.map(u => [String(u.id), u.price]));
        const options = ALL_UNITS.map(u => ({ id: u.id, label: u.label, price: priceByUnit.get(String(u.id)) }));

        if (! options.length) {
            unitSelect.innerHTML = '';
            unitSelect.disabled = true;
            return;
        }

        unitSelect.disabled = false;
        unitSelect.innerHTML = options.map(u => `<option value="${u.id}"${u.price !== undefined ? ` data-price="${u.price}"` : ''}>${u.label}</option>`).join('');
        // Defaults to the item's own base/first configured unit (not
        // just whichever unit happens to be first company-wide) when
        // this is a brand-new line with nothing already selected.
        unitSelect.value = selectedUnitId || catalogItem.units[0]?.id || options[0].id;
        return;
    }

    // Custom line (no linked catalog item): no per-item conversion or
    // price override exists, but the user can still pick any of the
    // company's units directly for display/ZATCA purposes.
    if (! ALL_UNITS.length) {
        unitSelect.innerHTML = '';
        unitSelect.disabled = true;
        return;
    }

    unitSelect.disabled = false;
    unitSelect.innerHTML = `<option value="">${@json(__('No unit'))}</option>` + ALL_UNITS.map(u => `<option value="${u.id}">${u.label}</option>`).join('');
    unitSelect.value = selectedUnitId || '';
}

// Retention is held back from the net subtotal (before the overall discount).
function afterRecalc(t) {
    const retentionRate = parseFloat(document.getElementById('retention_rate').value) || 0;
    const retentionRow = document.getElementById('retention-row');
    if (retentionRate > 0) {
        retentionRow.classList.remove('hidden');
        document.getElementById('summary-retention').textContent = fmt(t.subtotal * retentionRate / 100);
    } else {
        retentionRow.classList.add('hidden');
    }
}

document.getElementById('scan-line-barcode').addEventListener('click', () => {
    window.DaftariBarcodeScanner.open((code) => {
        const item = CATALOG.find(c => c.barcode && c.barcode === code);
        if (!item) {
            alert(@json(__('No item found with that barcode.')));
            return;
        }

        const existingRow = Array.from(tbody.querySelectorAll('tr')).find(
            tr => tr.querySelector('[data-role="item_id"]')?.value === String(item.id)
        );
        if (existingRow) {
            const qtyInput = existingRow.querySelector('[data-role="quantity"]');
            qtyInput.value = (parseFloat(qtyInput.value) || 0) + 1;
            recalc();
            return;
        }

        addRow({ item_id: item.id, description: item.name, quantity: 1, unit_price: (typeof defaultPriceFor === 'function' ? defaultPriceFor(item) : item.unit_price), vat_rate: clientVatOverride(item.vat_rate) });
    }, @json(__('Scan barcode')), @json(__('Point the camera at the item\'s barcode to add it as a line.')));
});
document.getElementById('discount_value').addEventListener('input', recalc);
document.getElementById('discount_type').addEventListener('change', recalc);
document.getElementById('retention_rate').addEventListener('input', recalc);

document.getElementById('add-retention-btn').addEventListener('click', () => {
    document.getElementById('retention-input-wrap').classList.remove('hidden');
    document.getElementById('add-retention-btn').classList.add('hidden');
});
if (parseFloat(document.getElementById('retention_rate').value) > 0) {
    document.getElementById('retention-input-wrap').classList.remove('hidden');
    document.getElementById('add-retention-btn').classList.add('hidden');
}

const paymentStatusSelect = document.getElementById('payment-status');
if (paymentStatusSelect) {
    paymentStatusSelect.addEventListener('change', (e) => {
        document.getElementById('amount-paid-wrap').classList.toggle('hidden', e.target.value !== 'partially_paid');
    });
}

const STORED_RATES = @json(\App\Models\ExchangeRate::latestMap($company->id));
document.getElementById('currency').addEventListener('change', (e) => {
    const stored = STORED_RATES[e.target.value];
    if (stored && e.target.selectedOptions[0].dataset.base !== '1') {
        document.getElementById('exchange_rate').value = stored;
    }
    const isBase = e.target.selectedOptions[0].dataset.base === '1';
    document.getElementById('exchange-rate-wrap').classList.toggle('hidden', isBase);
    if (isBase) {
        document.getElementById('exchange_rate').value = 1;
    }
});

if (EXISTING.length) {
    EXISTING.forEach(addRow);
} else {
    addRow();
}

document.getElementById('invoice-form').addEventListener('submit', (e) => {
    if (!tbody.querySelector('tr')) {
        e.preventDefault();
        alert(@json(__('Add at least one line item.')));
    }
});

// Payment-terms preset: recomputes the due date from issue_date + N days
// whenever the preset isn't "custom" — picking a different client (that
// has its own terms override) or changing the issue date both retrigger
// it, matching how the field would behave if it were server-computed.
(function () {
    const termsSelect = document.getElementById('payment-terms');
    const dueDateInput = document.getElementById('due-date');
    const issueDateInput = document.getElementById('pv-issue-date');
    const clientSelect = document.getElementById('pv-client');

    function applyTerms() {
        if (termsSelect.value === 'custom' || !issueDateInput.value) return;
        const issueDate = new Date(issueDateInput.value + 'T00:00:00');
        issueDate.setDate(issueDate.getDate() + parseInt(termsSelect.value, 10));
        dueDateInput.value = issueDate.toISOString().slice(0, 10);
    }

    termsSelect.addEventListener('change', applyTerms);
    issueDateInput.addEventListener('change', applyTerms);
    if (!dueDateInput.value) applyTerms();
    clientSelect.addEventListener('change', () => {
        const opt = clientSelect.selectedOptions[0];
        const days = opt ? opt.dataset.termsDays : '';
        if (days) {
            termsSelect.value = ['0', '15', '30', '45', '60'].includes(days) ? days : 'custom';
            if (termsSelect.value === 'custom') {
                const issueDate = new Date(issueDateInput.value + 'T00:00:00');
                issueDate.setDate(issueDate.getDate() + parseInt(days, 10));
                dueDateInput.value = issueDate.toISOString().slice(0, 10);
            } else {
                applyTerms();
            }
        }
    });
})();

// Standard (B2B) vs Simplified (B2C) isn't derived server-side — it's
// this plain select, which always defaulted to "standard" regardless of
// which client was picked. Auto-follow the selected client's VAT
// registration instead (VAT-registered → standard, unregistered →
// simplified) so picking a non-VAT client doesn't silently leave the
// invoice marked B2B, while still letting the user override it — once
// they've touched the Type field themselves, client changes stop
// overwriting it.
(function () {
    const clientSelect = document.getElementById('pv-client');
    const typeSelect = document.getElementById('pv-type');
    let typeTouchedByUser = false;

    typeSelect.addEventListener('change', () => { typeTouchedByUser = true; });

    clientSelect.addEventListener('change', () => {
        if (typeTouchedByUser) return;
        const opt = clientSelect.selectedOptions[0];
        if (! opt || ! opt.value) return;
        typeSelect.value = opt.dataset.vatRegistered === '1' ? 'standard' : 'simplified';
    });
})();


// Default customer discount: picking a client fills the overall discount with
// their standing percentage, unless the user has already typed a discount of
// their own on this document.
(function () {
    const clientSelect = document.getElementById('pv-client');
    const value = document.getElementById('discount_value');
    const type = document.getElementById('discount_type');
    if (! clientSelect || ! value || ! type) return;
    let touched = false;
    value.addEventListener('input', (e) => { if (e.isTrusted) touched = true; });
    type.addEventListener('change', (e) => { if (e.isTrusted) touched = true; });
    clientSelect.addEventListener('change', () => {
        const opt = clientSelect.selectedOptions[0];
        if (! opt || opt.dataset.defaultDiscount === undefined || touched) return;
        const pct = parseFloat(opt.dataset.defaultDiscount) || 0;
        type.value = 'percentage';
        value.value = pct > 0 ? pct : 0;
        value.dispatchEvent(new Event('input'));
    });
})();

document.getElementById('save-menu-toggle').addEventListener('click', () => {
    document.getElementById('save-menu').classList.toggle('hidden');
});
document.addEventListener('click', (e) => {
    if (! e.target.closest('#save-menu-toggle') && ! e.target.closest('#save-menu')) {
        document.getElementById('save-menu').classList.add('hidden');
    }
});

document.getElementById('preview-btn').addEventListener('click', () => {
    const clientSelect = document.getElementById('pv-client');
    document.getElementById('preview-client').textContent = clientSelect.selectedOptions[0]?.text || '—';
    document.getElementById('preview-date').textContent = document.getElementById('pv-issue-date').value || '';
    document.getElementById('preview-notes').textContent = document.getElementById('pv-notes').value || '';

    const t = computeTotals();
    const rows = [];
    tbody.querySelectorAll('tr').forEach(tr => {
        const description = escapeHtml(tr.querySelector('[data-role="description"]').value);
        const q = parseFloat(tr.querySelector('[data-role="quantity"]').value) || 0;
        const list = parseFloat(tr.querySelector('[data-role="unit_price"]').value) || 0;
        const p = netPrice(tr);
        const priceCell = p < list - 0.004
            ? `<span class="block text-xs text-slate-400 line-through">${fmt(list)}</span>${fmt(p)}`
            : fmt(p);
        rows.push(`<tr class="border-b border-slate-50"><td class="py-2">${description}</td><td class="py-2 text-end">${q}</td><td class="py-2 text-end">${priceCell}</td><td class="py-2 text-end">${fmt(q * p)}</td></tr>`);
    });
    document.getElementById('preview-items').innerHTML = rows.join('');
    const line = (label, value, cls) => `<div class="flex justify-between ${cls || 'text-slate-500'}"><span>${label}</span><span>${value}</span></div>`;
    document.getElementById('preview-totals').innerHTML =
        line(@json(__('Subtotal')), fmt(t.gross)) +
        (t.lineDiscount > 0.004 ? line(@json(__('Item discounts')), '-' + fmt(t.lineDiscount)) : '') +
        (t.discount > 0.004 ? line(@json(__('Discount')), '-' + fmt(t.discount)) : '') +
        line(@json(__('Total before VAT')), fmt(t.taxable)) +
        line(@json(__('VAT')), fmt(t.vat)) +
        line(@json(__('Total')), fmt(t.total), 'font-bold text-slate-900 border-t border-slate-100 pt-1');

    document.getElementById('preview-modal').showModal();
});
</script>
@endsection
