@extends('layouts.app')

@section('title', $invoice->exists ? __('Edit Invoice') : __('New Invoice'))

@section('content')
@php
$existingItems = $invoice->exists ? $invoice->items()->orderBy('sort_order')->get() : collect();
$company = auth()->user()->company;
$presetTermsDays = [0, 15, 30, 45, 60];
$initialTermsDays = $invoice->exists && $invoice->issue_date && $invoice->due_date
    ? (int) $invoice->issue_date->diffInDays($invoice->due_date)
    : ($defaultPaymentTermsDays ?? 30);
$initialTermsPreset = in_array($initialTermsDays, $presetTermsDays, true) ? (string) $initialTermsDays : 'custom';
@endphp

<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('Create invoice') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Manage invoices and track who owes you') }}</p>
    </div>
    <div class="flex items-center gap-3">
        <div class="relative">
            <div class="flex">
                <button type="submit" form="invoice-form" name="send_immediately" value="0" class="rounded-s-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save as draft') }}</button>
                <button type="button" id="save-menu-toggle" class="rounded-e-lg border-s border-brand-800 bg-brand-700 px-2 text-white hover:bg-brand-800">▾</button>
            </div>
            <div id="save-menu" class="hidden absolute end-0 mt-1 w-48 rounded-lg border border-slate-200 bg-white shadow-lg z-10">
                <button type="submit" form="invoice-form" name="send_immediately" value="1" class="block w-full text-start px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">{{ __('Save & send') }}</button>
            </div>
        </div>
        <button type="button" id="preview-btn" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Preview') }}</button>
        <a href="{{ route('app.invoices.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
    </div>
</div>

<form method="POST" action="{{ $invoice->exists ? route('app.invoices.update', $invoice) : route('app.invoices.store') }}" id="invoice-form" class="space-y-6">
    @csrf
    @if ($invoice->exists) @method('PUT') @endif

    <div class="bg-white rounded-xl border border-slate-100 p-6 flex items-start justify-between gap-6">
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

    <div class="bg-white rounded-xl border border-slate-100 p-6">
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
                    <option value="{{ $client->id }}" data-terms-days="{{ $client->payment_terms_days }}" data-vat-registered="{{ $client->is_vat_registered ? '1' : '0' }}" @selected(old('client_id', $invoice->client_id) == $client->id)>{{ $client->display_name }}</option>
                @endforeach
            </select>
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
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <div class="flex items-center justify-between mb-4 flex-wrap gap-3">
            <h2 class="font-semibold text-slate-900 flex items-center gap-2">
                <span class="inline-flex h-6 w-6 items-center justify-center rounded-md bg-brand-50 text-brand-600">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M2 4.75A.75.75 0 0 1 2.75 4h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 4.75Zm0 5A.75.75 0 0 1 2.75 9h14.5a.75.75 0 0 1 0 1.5H2.75A.75.75 0 0 1 2 9.75Zm0 5a.75.75 0 0 1 .75-.75h7.5a.75.75 0 0 1 0 1.5h-7.5a.75.75 0 0 1-.75-.75Z" clip-rule="evenodd"/></svg>
                </span>
                {{ __('Line items') }}
            </h2>
            <div class="flex items-center flex-wrap gap-3">
                @if ($warehouses->isNotEmpty())
                    {{--
                        QA audit finding: a native <select> sizes itself
                        to its longest option text (here, a warehouse's
                        full code + name) and won't shrink below that in
                        a flex row without min-w-0 — pushed this whole
                        card, and the page itself, wider than a 390px
                        viewport.
                    --}}
                    <select name="warehouse_id" class="min-w-0 max-w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('No stock deduction') }}</option>
                        @foreach ($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}" @selected(old('warehouse_id', $invoice->warehouse_id ?? $warehouse->id) == $warehouse->id)>{{ $warehouse->code }} — {{ $warehouse->name }}</option>
                        @endforeach
                    </select>
                @endif
                <button type="button" id="scan-line-barcode" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('Scan barcode') }}</button>
                <button type="button" id="add-row" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Add line') }}</button>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm" id="items-table">
                <thead>
                    <tr class="text-left text-slate-500 border-b border-slate-100">
                        <th class="py-2 pe-2 w-6"></th>
                        <th class="py-2 pe-3 font-medium w-1/5">{{ __('Item') }}</th>
                        <th class="py-2 pe-3 font-medium">{{ __('Description') }}</th>
                        <th class="py-2 pe-3 font-medium w-20">{{ __('Qty') }}</th>
                        <th class="py-2 pe-3 font-medium w-28">{{ __('Unit') }}</th>
                        <th class="py-2 pe-3 font-medium w-28">{{ __('Unit price') }}</th>
                        <th class="py-2 pe-3 font-medium w-28">{{ __('Discount / unit') }}</th>
                        <th class="py-2 pe-3 font-medium w-24">{{ __('VAT %') }}</th>
                        <th class="py-2 pe-3 font-medium w-28">{{ __('Line total') }}</th>
                        <th class="py-2 w-8"></th>
                    </tr>
                </thead>
                <tbody id="items-body"></tbody>
            </table>
        </div>

        <div class="mt-6 flex flex-col sm:flex-row justify-between gap-6">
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
            <div class="w-full max-w-xs space-y-2 text-sm bg-slate-50 rounded-xl border border-slate-100 p-4">
                <div class="flex justify-between text-slate-500"><span>{{ __('Subtotal') }}</span><span id="summary-subtotal" class="font-medium text-slate-700">{{ \App\Support\Money::format(0) }}</span></div>
                <div class="flex justify-between items-center text-slate-500">
                    <span>{{ __('Discount') }}</span>
                    <div class="flex items-center gap-1">
                        <input type="number" step="0.01" min="0" name="discount_value" id="discount_value" value="{{ old('discount_value', $invoice->discount_value ?? 0) }}" class="w-20 rounded-lg border border-slate-200 bg-white text-end focus:border-brand-500 focus:ring-brand-500">
                        <select name="discount_type" id="discount_type" class="rounded-lg border border-slate-200 bg-white text-xs focus:border-brand-500 focus:ring-brand-500">
                            <option value="fixed" @selected(old('discount_type', $invoice->discount_type ?? 'fixed') === 'fixed')>{{ __('Fixed') }}</option>
                            <option value="percentage" @selected(old('discount_type', $invoice->discount_type ?? 'fixed') === 'percentage')>%</option>
                        </select>
                    </div>
                </div>
                <div class="flex justify-between text-slate-500"><span>{{ __('VAT') }}</span><span id="summary-vat" class="font-medium text-slate-700">{{ \App\Support\Money::format(0) }}</span></div>
                <div class="flex justify-between font-bold text-slate-900 text-base pt-2 border-t border-slate-200"><span>{{ __('Total') }}</span><span id="summary-total">{{ \App\Support\Money::format(0) }}</span></div>
                <div id="retention-row" class="hidden flex justify-between text-slate-500"><span>{{ __('Retention held') }}</span><span id="summary-retention">{{ \App\Support\Money::format(0) }}</span></div>
                <button type="button" id="add-retention-btn" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('+ Add retention') }}</button>
                <div id="retention-input-wrap" class="hidden flex items-center justify-between text-slate-500">
                    <span>{{ __('Retention %') }}</span>
                    <input type="number" step="0.01" min="0" max="100" name="retention_rate" id="retention_rate" value="{{ old('retention_rate', $invoice->retention_rate ?? 0) }}" class="w-28 rounded-lg border border-slate-200 bg-white text-end focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <label class="block text-sm font-medium text-slate-700">{{ __('Notes') }}</label>
        <textarea name="notes" id="pv-notes" rows="3" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $invoice->notes) }}</textarea>
    </div>

    @if ($invoice->exists)
        <p class="text-xs text-slate-400">{{ __('Manage attachments from the invoice page after saving.') }}</p>
    @else
        <p class="text-xs text-slate-400">{{ __('Attachments can be added once the invoice is saved.') }}</p>
    @endif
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
                <div class="flex justify-between text-slate-500"><span>{{ __('Subtotal') }}</span><span id="preview-subtotal"></span></div>
                <div class="flex justify-between text-slate-500"><span>{{ __('VAT') }}</span><span id="preview-vat"></span></div>
                <div class="flex justify-between font-bold text-slate-900 border-t border-slate-100 pt-1"><span>{{ __('Total') }}</span><span id="preview-total"></span></div>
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

const CURRENCY_SYMBOL = '{{ \App\Support\Money::symbol() }}';
function fmt(n) {
    return CURRENCY_SYMBOL + ' ' + (Math.round(n * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

@include('user.partials.item-picker', ['priceMap' => \App\Models\PriceList::clientPriceMap()])

function addRow(data) {
    data = data || { item_id: '', description: '', quantity: 1, unit_price: 0, vat_rate: {{ \App\Models\TaxRate::defaultRate(auth()->user()->company_id) }} };
    const i = rowIndex++;
    const tr = document.createElement('tr');
    tr.className = 'border-b border-slate-50 hover:bg-slate-50/70';
    tr.innerHTML = `
        <td class="py-2 pe-2 text-center align-middle">
            <span draggable="true" data-role="drag-handle" class="inline-block cursor-grab select-none text-slate-300 hover:text-slate-500 active:cursor-grabbing" title="${@json(__('Drag to reorder'))}">⠿</span>
        </td>
        <td class="py-2 pe-3">${itemCellHtml(i, data)}</td>
        <td class="py-2 pe-3"><input type="text" name="items[${i}][description]" data-role="description" value="${escapeHtml(data.description || '')}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0.01" name="items[${i}][quantity]" data-role="quantity" value="${data.quantity}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><select name="items[${i}][unit_id]" data-role="unit" disabled class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></select></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" name="items[${i}][unit_price]" data-role="unit_price" value="${data.unit_price}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3"><div class="flex items-center gap-1"><input type="number" step="0.01" min="0" name="items[${i}][discount_value]" data-role="discount_value" value="${data.discount_value || ''}" placeholder="0" class="w-full min-w-0 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"><select name="items[${i}][discount_type]" data-role="discount_type" class="rounded-lg border border-slate-200 px-1 text-xs focus:border-brand-500 focus:ring-brand-500"><option value="fixed" ${data.discount_type === 'percent' ? '' : 'selected'}>${CURRENCY_SYMBOL}</option><option value="percent" ${data.discount_type === 'percent' ? 'selected' : ''}>%</option></select></div></td>
        <td class="py-2 pe-3"><input type="number" step="0.01" min="0" max="100" name="items[${i}][vat_rate]" data-role="vat_rate" value="${data.vat_rate}" required class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500"></td>
        <td class="py-2 pe-3 text-slate-700" data-role="line_total">${CURRENCY_SYMBOL} 0.00</td>
        <td class="py-2"><button type="button" data-role="remove" class="text-slate-400 hover:text-red-600">&times;</button></td>
    `;
    tbody.appendChild(tr);

    wireItemPicker(tr, data);

    populateUnitOptions(tr, data.item_id, data.unit_id);

    tr.querySelector('[data-role="unit"]').addEventListener('change', () => {
        const unitSelect = tr.querySelector('[data-role="unit"]');
        const opt = unitSelect.selectedOptions[0];
        if (opt && opt.dataset.price !== undefined) {
            tr.querySelector('[data-role="unit_price"]').value = opt.dataset.price;
        }
        recalc();
    });

    tr.querySelectorAll('input[type="number"]').forEach(el => el.addEventListener('input', recalc));
    tr.querySelector('[data-role="discount_type"]').addEventListener('change', recalc);
    tr.querySelector('[data-role="remove"]').addEventListener('click', () => { tr.remove(); recalc(); });

    recalc();
}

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

function discountAmount(subtotal) {
    const value = parseFloat(document.getElementById('discount_value').value) || 0;
    return document.getElementById('discount_type').value === 'percentage' ? subtotal * value / 100 : value;
}

function netPrice(tr) {
    // Price after the line discount (fixed amount per unit, or percent) —
    // mirrors App\Support\LineDiscount on the server.
    const list = parseFloat(tr.querySelector('[data-role="unit_price"]').value) || 0;
    const dv = parseFloat(tr.querySelector('[data-role="discount_value"]').value) || 0;
    if (dv <= 0 || list <= 0) return list;
    const type = tr.querySelector('[data-role="discount_type"]').value;
    const net = type === 'percent' ? list * (1 - Math.min(dv, 100) / 100) : list - Math.min(dv, list);
    return Math.round(net * 100) / 100;
}

function recalc() {
    let subtotal = 0, vat = 0;
    tbody.querySelectorAll('tr').forEach(tr => {
        const q = parseFloat(tr.querySelector('[data-role="quantity"]').value) || 0;
        const p = netPrice(tr);
        const v = parseFloat(tr.querySelector('[data-role="vat_rate"]').value) || 0;
        const lineSub = q * p;
        const lineVat = lineSub * (v / 100);
        tr.querySelector('[data-role="line_total"]').textContent = fmt(lineSub + lineVat);
        subtotal += lineSub;
        vat += lineVat;
    });
    const discount = discountAmount(subtotal);
    document.getElementById('summary-subtotal').textContent = fmt(subtotal);
    document.getElementById('summary-vat').textContent = fmt(vat);
    document.getElementById('summary-total').textContent = fmt(subtotal - discount + vat);

    const retentionRate = parseFloat(document.getElementById('retention_rate').value) || 0;
    const retentionAmount = subtotal * retentionRate / 100;
    const retentionRow = document.getElementById('retention-row');
    if (retentionRate > 0) {
        retentionRow.classList.remove('hidden');
        document.getElementById('summary-retention').textContent = fmt(retentionAmount);
    } else {
        retentionRow.classList.add('hidden');
    }
}

document.getElementById('add-row').addEventListener('click', () => addRow());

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

        addRow({ item_id: item.id, description: item.name, quantity: 1, unit_price: (typeof defaultPriceFor === 'function' ? defaultPriceFor(item) : item.unit_price), vat_rate: item.vat_rate });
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

document.getElementById('currency').addEventListener('change', (e) => {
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

    let subtotal = 0, vat = 0;
    const rows = [];
    tbody.querySelectorAll('tr').forEach(tr => {
        const description = tr.querySelector('[data-role="description"]').value;
        const q = parseFloat(tr.querySelector('[data-role="quantity"]').value) || 0;
        const p = netPrice(tr);
        const v = parseFloat(tr.querySelector('[data-role="vat_rate"]').value) || 0;
        const lineSub = q * p;
        subtotal += lineSub;
        vat += lineSub * (v / 100);
        rows.push(`<tr class="border-b border-slate-50"><td class="py-2">${description}</td><td class="py-2 text-end">${q}</td><td class="py-2 text-end">${fmt(p)}</td><td class="py-2 text-end">${fmt(lineSub)}</td></tr>`);
    });
    document.getElementById('preview-items').innerHTML = rows.join('');
    document.getElementById('preview-subtotal').textContent = fmt(subtotal);
    document.getElementById('preview-vat').textContent = fmt(vat);
    document.getElementById('preview-total').textContent = fmt(subtotal + vat - discountAmount(subtotal));

    document.getElementById('preview-modal').showModal();
});
</script>
@endsection
