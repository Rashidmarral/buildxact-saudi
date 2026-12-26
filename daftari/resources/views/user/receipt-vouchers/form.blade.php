@extends('layouts.app')

@section('title', isset($voucher) ? __('Edit Receipt Voucher') : __('New Receipt Voucher'))

@section('content')
<div class="mb-2">
    <h2 class="text-lg font-semibold text-slate-900">{{ isset($voucher) ? __('Edit Receipt Voucher') : __('New Receipt Voucher') }}</h2>
    <p class="text-sm text-slate-500 mt-1">{{ __('Create a clear voucher with the amount, party, and payment details in one place.') }}</p>
</div>

<form method="POST" action="{{ isset($voucher) ? route('app.receipt-vouchers.update', $voucher) : route('app.receipt-vouchers.store') }}">
    @csrf
    @if (isset($voucher))
        @method('PUT')
    @endif

    <div class="flex items-center justify-between my-6">
        <a href="{{ isset($voucher) ? route('app.receipt-vouchers.show', $voucher) : route('app.receipt-vouchers.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">&larr; {{ __('Back') }}</a>
        <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ isset($voucher) ? __('Update') : __('Save') }}</button>
    </div>

    <div class="grid lg:grid-cols-2 gap-6">
        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h3 class="font-semibold text-slate-900">{{ __('Party details') }}</h3>
            <p class="text-xs text-slate-500 mt-1 mb-4">{{ __('Choose a party from your records or enter the details manually.') }}</p>

            <div class="flex items-center gap-1 mb-5 text-sm bg-slate-100 rounded-lg p-1 w-fit">
                <button type="button" data-tab="manual" class="party-tab rounded-md px-3 py-1.5 font-semibold bg-white shadow-sm">{{ __('Manual') }}</button>
                <button type="button" data-tab="customer" class="party-tab rounded-md px-3 py-1.5 font-semibold text-slate-500">{{ __('Customer') }}</button>
                <button type="button" data-tab="supplier" class="party-tab rounded-md px-3 py-1.5 font-semibold text-slate-500">{{ __('Supplier') }}</button>
                <button type="button" data-tab="employee" class="party-tab rounded-md px-3 py-1.5 font-semibold text-slate-500">{{ __('Employee') }}</button>
            </div>
            <input type="hidden" name="party_type" id="party_type" value="{{ old('party_type', $voucher->party_type ?? request()->query('party_type', 'manual')) }}">

            <div id="panel-employee" class="party-panel hidden mb-4">
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Employee') }}</label>
                <select name="employee_id" id="employee_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('Select an employee') }}</option>
                    @foreach ($employees as $employee)
                        <option value="{{ $employee->id }}" @selected(old('employee_id', $voucher->employee_id ?? null) == $employee->id)>{{ $employee->full_name }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-slate-400">{{ __('A repayment of a cash advance from this employee — see Reports → Employee Advances for who still owes what.') }}</p>
            </div>

            <div id="panel-customer" class="party-panel hidden space-y-4 mb-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Customer') }}</label>
                    <select name="client_id" id="client_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('Select a customer') }}</option>
                        @foreach ($clients as $client)
                            <option value="{{ $client->id }}" @selected(old('client_id', $voucher->client_id ?? null) == $client->id)>{{ $client->display_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Apply to invoice (optional)') }}</label>
                    <select name="invoice_id" id="invoice_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('None') }}</option>
                    </select>
                    <p class="mt-1 text-xs text-slate-400">{{ __('Selecting an invoice fills in the amount and item details below — you can still edit them.') }}</p>
                </div>
                <div id="invoice-summary" class="hidden rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs">
                    <div class="flex items-center justify-between font-semibold text-slate-700">
                        <span id="invoice-summary-number"></span>
                        <span id="invoice-summary-date"></span>
                    </div>
                    <ul id="invoice-summary-items" class="mt-2 space-y-0.5 text-slate-500"></ul>
                    <div class="mt-2 pt-2 border-t border-slate-200 flex items-center justify-between text-slate-700">
                        <span>{{ __('Total') }}: <span id="invoice-summary-total" class="font-semibold"></span></span>
                        <span>{{ __('Balance due') }}: <span id="invoice-summary-balance" class="font-semibold"></span></span>
                    </div>
                </div>
                <div>
                    <label class="flex items-center gap-2 text-xs font-semibold text-slate-600">
                        <input type="checkbox" id="split-toggle">
                        {{ __('This one payment settles more than one invoice') }}
                    </label>
                    <p class="mt-1 text-xs text-slate-400">{{ __('Use this when one real transfer needs to be applied across several invoices — the statement will still show it as a single payment, with its own date and reference, matching exactly what the client sent.') }}</p>
                </div>
                <div id="allocations-section" class="hidden rounded-lg border border-slate-200 p-3">
                    <table class="w-full text-xs">
                        <thead>
                            <tr class="text-left text-slate-500">
                                <th class="py-1 font-medium">{{ __('Invoice') }}</th>
                                <th class="py-1 font-medium w-28 text-end">{{ __('Amount') }}</th>
                                <th class="py-1"></th>
                            </tr>
                        </thead>
                        <tbody id="allocations-body"></tbody>
                    </table>
                    <button type="button" id="add-allocation-row" class="mt-2 text-xs font-semibold text-brand-700 hover:underline">{{ __('+ Add invoice') }}</button>
                    <p class="mt-2 text-xs text-slate-500">{{ __('Allocated') }}: <span id="allocations-total" class="font-semibold">0.00</span> {{ __('of') }} <span id="allocations-voucher-amount" class="font-semibold">0.00</span></p>
                    @error('allocations')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
            </div>

            <div id="panel-supplier" class="party-panel hidden mb-4">
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Supplier') }}</label>
                <select name="supplier_id" id="supplier_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('Select a supplier') }}</option>
                    @foreach ($suppliers as $supplier)
                        <option value="{{ $supplier->id }}" @selected(old('supplier_id', $voucher->supplier_id ?? request()->query('supplier_id')) == $supplier->id)>{{ $supplier->display_name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Party name (Arabic)') }}</label>
                    <input type="text" name="party_name_ar" id="party_name_ar" value="{{ old('party_name_ar', $voucher->party_name_ar ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Party name (English)') }}</label>
                    <input type="text" name="payer_name" id="payer_name" value="{{ old('payer_name', $voucher->payer_name ?? request()->query('payer_name', '')) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('VAT number') }}</label>
                    <input type="text" name="party_vat_number" id="party_vat_number" value="{{ old('party_vat_number', $voucher->party_vat_number ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Phone') }}</label>
                    <input type="text" name="party_phone" id="party_phone" value="{{ old('party_phone', $voucher->party_phone ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Email') }}</label>
                    <input type="email" name="party_email" id="party_email" value="{{ old('party_email', $voucher->party_email ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Address') }}</label>
                    <input type="text" name="party_address" id="party_address" value="{{ old('party_address', $voucher->party_address ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h3 class="font-semibold text-slate-900">{{ __('Voucher details') }}</h3>
            <p class="text-xs text-slate-500 mt-1 mb-4">{{ __('Enter the date, accounts, and amount for this voucher.') }}</p>

            <div class="space-y-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Voucher date') }}</label>
                    <input type="date" name="date" value="{{ old('date', optional($voucher ?? null)->date?->toDateString() ?? now()->toDateString()) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Debit Account (Money In)') }}</label>
                        <select name="bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('Select an account') }}</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}" @selected(old('bank_account_id', $voucher->bank_account_id ?? null) == $account->id)>{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Credit Account (optional)') }}</label>
                        <select name="counter_account_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('Automatic') }}</option>
                            @foreach ($glAccounts as $gl)
                                <option value="{{ $gl->id }}" @selected(old('counter_account_id', $voucher->counter_account_id ?? null) == $gl->id)>{{ $gl->label() }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-400">{{ __('Leave on Automatic to post against Accounts Receivable / Other Income as usual.') }}</p>
                    </div>
                </div>
                <div class="sm:col-span-2">
                    <label class="flex items-start gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="settles_opening_balance" value="1" @checked(old('settles_opening_balance')) class="mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <span>{{ __('Apply to the customer\'s opening balance (carried-forward balance)') }}<span class="block text-xs text-slate-400">{{ __('Customer/supplier vouchers only — not combined with an invoice, bill or custom account.') }}</span></span>
                    </label>
                </div>
                <div class="sm:col-span-2">
                    <label class="flex items-start gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="is_supplier_refund" value="1" @checked(old('is_supplier_refund', request()->query('is_supplier_refund'))) class="mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <span>{{ __('Supplier refund (money received back from a supplier)') }}<span class="block text-xs text-slate-400">{{ __('Suppliers only. Credits the supplier\'s payable — offsetting a purchase return or overpayment — instead of being booked as Other Income.') }}</span></span>
                    </label>
                </div>
                @php
                    $refundAdvances = \App\Models\PaymentVoucher::where('is_supplier_advance', true)->where('status', 'issued')->whereNotNull('supplier_id')
                        ->with('supplier:id,name')->get()
                        ->filter(fn ($a) => $a->advanceRemaining($voucher->id ?? null) > 0.004 || (int) ($voucher->refunded_advance_id ?? 0) === $a->id);
                @endphp
                @if ($refundAdvances->isNotEmpty())
                    <div class="sm:col-span-2" id="refund-advance-row">
                        <label for="refunded_advance_id" class="block text-xs font-semibold uppercase text-slate-500">{{ __('Return a supplier advance (optional)') }}</label>
                        <select name="refunded_advance_id" id="refunded_advance_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('Not an advance — refund other money owed') }}</option>
                            @foreach ($refundAdvances as $a)
                                <option value="{{ $a->id }}" data-supplier="{{ $a->supplier_id }}" @selected((int) old('refunded_advance_id', $voucher->refunded_advance_id ?? 0) === $a->id)>{{ $a->supplier?->name }} · {{ $a->voucher_number }} — {{ number_format($a->advanceRemaining($voucher->id ?? null), 2) }} {{ __('available') }}</option>
                            @endforeach
                        </select>
                        @error('refunded_advance_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        <p class="mt-1 text-xs text-slate-400">{{ __('Pick the advance this refund returns, so it can no longer be linked to a bill. Leave it empty to receive back money from a purchase return or an overpayment.') }}</p>
                    </div>
                    <script>
                        (function () {
                            const supplier = document.getElementById('supplier_id'), advance = document.getElementById('refunded_advance_id');
                            if (!supplier || !advance) return;
                            const filter = () => {
                                [...advance.options].forEach(o => {
                                    o.hidden = !!o.dataset.supplier && o.dataset.supplier !== supplier.value;
                                    if (o.hidden && o.selected) advance.value = '';
                                });
                            };
                            supplier.addEventListener('change', filter);
                            filter();
                        })();
                    </script>
                @endif
                <div class="sm:col-span-2">
                    <label class="flex items-start gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="is_customer_deposit" value="1" @checked(old('is_customer_deposit')) class="mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <span>{{ __('Customer deposit / advance payment (not income yet)') }}<span class="block text-xs text-slate-400">{{ __('Customers only, with no invoice. Held as a credit on the customer\'s account and shown on their statement instead of being booked to Other Income.') }}</span></span>
                    </label>
                </div>
                @if (app(\App\Services\Features\FeatureAccessService::class)->enabled(auth()->user()->company, 'project_cash_flow'))
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Project (optional)') }}</label>
                        <select name="project_id" id="project_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('None') }}</option>
                            @foreach ($projects as $project)
                                <option value="{{ $project->id }}" @selected(old('project_id', $voucher->project_id ?? $prefillProjectId ?? null) == $project->id)>{{ $project->name }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-400">{{ __('Tags this receipt for the Project Cash Flow statement. Filled in automatically when the linked invoice already has a project.') }}</p>
                    </div>
                @endif
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Amount') }}</label>
                    <input type="number" step="0.01" min="0.01" name="amount" id="amount" value="{{ old('amount', $voucher->amount ?? request()->query('amount', '')) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Bank / card fee') }} <span class="font-normal normal-case text-slate-400">({{ __('optional') }})</span></label>
                    <input type="number" step="0.01" min="0" name="fee_amount" id="fee_amount" value="{{ old('fee_amount', (float) ($voucher->fee_amount ?? 0) > 0 ? $voucher->fee_amount : '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Payment method') }}</label>
                    <select name="method" id="method" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        @php $currentMethod = old('method', $voucher->method ?? 'cash'); @endphp
                        <option value="cash" @selected($currentMethod === 'cash')>{{ __('Cash') }}</option>
                        <option value="bank_transfer" @selected($currentMethod === 'bank_transfer')>{{ __('Bank transfer') }}</option>
                        <option value="card" @selected($currentMethod === 'card')>{{ __('Card') }}</option>
                        <option value="cheque" @selected($currentMethod === 'cheque')>{{ __('Cheque') }}</option>
                    </select>
                </div>
            </div>

            <div id="cheque-fields" class="grid sm:grid-cols-2 gap-4 mt-4" style="{{ $currentMethod === 'cheque' ? '' : 'display:none' }}">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Cheque number') }}</label>
                    <input type="text" name="cheque_number" value="{{ old('cheque_number', $voucher->cheque_number ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Cheque date') }}</label>
                    <input type="date" name="cheque_date" value="{{ old('cheque_date', optional($voucher->cheque_date ?? null)->format('Y-m-d')) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <p class="mt-1 text-xs text-slate-400">{{ __('The customer settles today, but this holds as a post-dated cheque until you mark it cleared once it actually clears the bank.') }}</p>
                </div>
            </div>

            <div class="mt-6">
                <h4 class="font-semibold text-slate-900">{{ __('Additional details') }}</h4>
                <p class="text-xs text-slate-500 mt-1 mb-3">{{ __('Add a reference or description to make the transaction easier to find later.') }}</p>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Reference') }}</label>
                <input type="text" name="reference" placeholder="{{ __('e.g. IBAN, transaction ID, cheque number') }}" value="{{ old('reference', $voucher->reference ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <p class="mt-1 text-xs text-slate-400">{{ __('For an online bank transfer, note the payer\'s IBAN/account or the transfer\'s transaction ID here so it\'s easy to match against the bank statement later.') }}</p>
                <label class="block text-xs font-semibold uppercase text-slate-500 mt-4">{{ __('For') }}</label>
                <textarea name="notes" id="notes" rows="2" placeholder="{{ __('What is this receipt for? e.g. a service or product description.') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $voucher->notes ?? request()->query('notes', '')) }}</textarea>
                <p class="mt-1 text-xs text-slate-400">{{ __('Printed on the voucher next to "For".') }}</p>
                <label class="block text-xs font-semibold uppercase text-slate-500 mt-4">{{ __('For (Arabic)') }}</label>
                <textarea name="notes_ar" id="notes_ar" dir="rtl" rows="2" placeholder="{{ __('Arabic description, if different from the "For" text above.') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes_ar', $voucher->notes_ar ?? '') }}</textarea>
                <p class="mt-1 text-xs text-slate-400">{{ __('Printed next to "وذلك مقابل". Leave blank to reuse the English text.') }}</p>
            </div>
        </div>
    </div>
</form>

@php
    $suppliersDataJson = $suppliersData;
    $clientsDataJson = $clientsData;
    $employeesDataJson = $employeesData;
@endphp
<script>
(function () {
    const suppliersData = @json($suppliersDataJson);
    const clientsData = @json($clientsDataJson);
    const employeesData = @json($employeesDataJson);
    const initialInvoiceId = {{ old('invoice_id', $voucher->invoice_id ?? '') ? (int) old('invoice_id', $voucher->invoice_id) : 'null' }};
    const currentInvoice = @json($currentInvoice ?? null);

    const methodSelect = document.getElementById('method');
    const chequeFields = document.getElementById('cheque-fields');
    methodSelect.addEventListener('change', () => {
        chequeFields.style.display = methodSelect.value === 'cheque' ? '' : 'none';
    });

    const tabs = document.querySelectorAll('.party-tab');
    const typeInput = document.getElementById('party_type');
    const panels = { customer: document.getElementById('panel-customer'), supplier: document.getElementById('panel-supplier'), employee: document.getElementById('panel-employee') };

    function activate(tab) {
        typeInput.value = tab;
        tabs.forEach(btn => {
            const active = btn.dataset.tab === tab;
            btn.classList.toggle('bg-white', active);
            btn.classList.toggle('shadow-sm', active);
            btn.classList.toggle('text-slate-500', !active);
            btn.classList.toggle('font-semibold', true);
        });
        Object.entries(panels).forEach(([key, el]) => el.classList.toggle('hidden', key !== tab));
    }

    tabs.forEach(btn => btn.addEventListener('click', () => activate(btn.dataset.tab)));
    activate(typeInput.value || 'manual');

    function fillPartyFields(data) {
        if (!data) return;
        document.getElementById('party_name_ar').value = data.name_ar || '';
        document.getElementById('payer_name').value = data.name || '';
        document.getElementById('party_vat_number').value = data.vat_number || '';
        document.getElementById('party_phone').value = data.phone || '';
        document.getElementById('party_email').value = data.email || '';
        document.getElementById('party_address').value = data.address || '';
    }

    const supplierSelect = document.getElementById('supplier_id');
    supplierSelect.addEventListener('change', () => fillPartyFields(suppliersData[supplierSelect.value]));

    const clientSelect = document.getElementById('client_id');
    clientSelect.addEventListener('change', () => fillPartyFields(clientsData[clientSelect.value]));

    const employeeSelect = document.getElementById('employee_id');
    employeeSelect.addEventListener('change', () => fillPartyFields(employeesData[employeeSelect.value]));

    const invoiceSelect = document.getElementById('invoice_id');
    const amountInput = document.getElementById('amount');
    const notesInput = document.getElementById('notes');
    const summaryBox = document.getElementById('invoice-summary');
    const summaryNumber = document.getElementById('invoice-summary-number');
    const summaryDate = document.getElementById('invoice-summary-date');
    const summaryItems = document.getElementById('invoice-summary-items');
    const summaryTotal = document.getElementById('invoice-summary-total');
    const summaryBalance = document.getElementById('invoice-summary-balance');
    let invoicesById = {};

    function addInvoiceOption(invoice) {
        if (invoicesById[invoice.id]) return;
        invoicesById[invoice.id] = invoice;
        const opt = document.createElement('option');
        opt.value = invoice.id;
        // An invoice already settled to zero (or less) can still be
        // selected — e.g. to correct a misallocated voucher, or to
        // attach one more real transfer discovered after the fact —
        // the "(fully paid)" suffix is just so it's obvious why its
        // balance reads SAR 0.00 instead of hiding it from the list.
        const settled = parseFloat(invoice.balance) <= 0;
        opt.textContent = invoice.invoice_number + ' — SAR ' + invoice.balance + (settled ? ' ' + @json(__('(fully paid)')) : '');
        invoiceSelect.appendChild(opt);
    }

    function loadInvoices(preselectId) {
        invoiceSelect.innerHTML = '<option value="">' + @json(__('None')) + '</option>';
        invoicesById = {};
        summaryBox.classList.add('hidden');
        if (!clientSelect.value) return;
        fetch('{{ url('/app/clients') }}/' + clientSelect.value + '/outstanding-invoices')
            .then(r => r.json())
            .then(invoices => {
                invoices.forEach(addInvoiceOption);
                // The invoice currently linked to this voucher may already
                // be fully settled by this very payment and so be missing
                // from the outstanding list — keep it selectable regardless.
                if (currentInvoice && preselectId && String(currentInvoice.id) === String(preselectId)) {
                    addInvoiceOption(currentInvoice);
                }
                if (preselectId && invoicesById[preselectId]) {
                    invoiceSelect.value = preselectId;
                    applyInvoiceSelection();
                }
                if (typeof refreshAllocationRowOptions === 'function') {
                    refreshAllocationRowOptions();
                }
            });
    }

    // If the module is off this element doesn't exist — every call below
    // is written to tolerate that (no project field to fill/lock at all).
    const projectSelect = document.getElementById('project_id');

    function applyInvoiceSelection() {
        const invoice = invoicesById[invoiceSelect.value];
        if (!invoice) {
            summaryBox.classList.add('hidden');
            if (projectSelect) projectSelect.classList.remove('pointer-events-none', 'bg-slate-100');
            return;
        }

        // An invoice that already belongs to a project always wins — locks
        // the field (visually, not via `disabled`, which would drop it
        // from the submitted form data) so this voucher can never disagree
        // with its invoice about which project the cash belongs to. An
        // invoice with no project leaves the choice free.
        if (projectSelect) {
            if (invoice.project_id) {
                projectSelect.value = invoice.project_id;
                projectSelect.classList.add('pointer-events-none', 'bg-slate-100');
            } else {
                projectSelect.classList.remove('pointer-events-none', 'bg-slate-100');
            }
        }

        summaryBox.classList.remove('hidden');
        summaryNumber.textContent = invoice.invoice_number;
        summaryDate.textContent = invoice.date;
        summaryTotal.textContent = 'SAR ' + invoice.total;
        summaryBalance.textContent = 'SAR ' + invoice.balance;
        summaryItems.innerHTML = '';
        invoice.items.forEach(line => {
            const li = document.createElement('li');
            li.textContent = line.description + (line.quantity ? ' × ' + line.quantity : '');
            summaryItems.appendChild(li);
        });

        if (!amountInput.value) {
            amountInput.value = invoice.balance.replace(/,/g, '');
        }
        if (!notesInput.value) {
            const itemList = invoice.items.map(line => line.description).join(', ');
            notesInput.value = @json(__('Invoice')) + ' ' + invoice.invoice_number + (itemList ? ' — ' + itemList : '');
        }
    }

    clientSelect.addEventListener('change', () => loadInvoices());
    invoiceSelect.addEventListener('change', () => applyInvoiceSelection());

    // "how can i allocate same invoice for different receipt voucher" /
    // "there is one transfer reference how can i deal with it" — lets
    // this one voucher's real amount settle more than one invoice,
    // instead of being recorded as several separate vouchers that no
    // longer match what the client actually sent.
    const splitToggle = document.getElementById('split-toggle');
    const allocationsSection = document.getElementById('allocations-section');
    const allocationsBody = document.getElementById('allocations-body');
    const addAllocationRowBtn = document.getElementById('add-allocation-row');
    const allocationsTotalEl = document.getElementById('allocations-total');
    const allocationsVoucherAmountEl = document.getElementById('allocations-voucher-amount');
    const existingAllocations = @json(old('allocations') ? array_values(old('allocations')) : ($existingAllocations ?? []));
    let allocationRowIndex = 0;

    function invoiceOptionsHtml(selectedId) {
        let html = '<option value="">' + @json(__('Select invoice')) + '</option>';
        Object.values(invoicesById).forEach(invoice => {
            const settled = parseFloat(invoice.balance) <= 0;
            const label = invoice.invoice_number + ' — SAR ' + invoice.balance + (settled ? ' ' + @json(__('(fully paid)')) : '');
            html += '<option value="' + invoice.id + '"' + (String(selectedId) === String(invoice.id) ? ' selected' : '') + '>' + label + '</option>';
        });
        return html;
    }

    function refreshAllocationRowOptions() {
        allocationsBody.querySelectorAll('select').forEach(select => {
            const current = select.value;
            select.innerHTML = invoiceOptionsHtml(current);
        });
    }

    function recalcAllocationsTotal() {
        let sum = 0;
        allocationsBody.querySelectorAll('input[type="number"]').forEach(input => {
            sum += parseFloat(input.value) || 0;
        });
        allocationsTotalEl.textContent = sum.toFixed(2);
        allocationsVoucherAmountEl.textContent = (parseFloat(amountInput.value) || 0).toFixed(2);
    }

    function addAllocationRow(prefill) {
        const i = allocationRowIndex++;
        const row = document.createElement('tr');
        row.innerHTML = `
            <td class="py-1 pe-2"><select name="allocations[${i}][invoice_id]" class="w-full rounded-lg border border-slate-200 text-xs focus:border-brand-500 focus:ring-brand-500">${invoiceOptionsHtml(prefill ? prefill.invoice_id : '')}</select></td>
            <td class="py-1 pe-2"><input type="number" step="0.01" min="0.01" name="allocations[${i}][amount]" value="${prefill ? prefill.amount : ''}" class="w-full rounded-lg border border-slate-200 text-xs text-end focus:border-brand-500 focus:ring-brand-500"></td>
            <td class="py-1 text-end"><button type="button" class="remove-allocation-row text-xs text-slate-400 hover:text-red-600">${@json(__('Remove'))}</button></td>
        `;
        allocationsBody.appendChild(row);
        row.querySelector('input[type="number"]').addEventListener('input', recalcAllocationsTotal);
        row.querySelector('.remove-allocation-row').addEventListener('click', () => { row.remove(); recalcAllocationsTotal(); });
        recalcAllocationsTotal();
    }

    function setSplitMode(on) {
        allocationsSection.classList.toggle('hidden', !on);
        invoiceSelect.closest('div').classList.toggle('hidden', on);
        if (on) {
            invoiceSelect.value = '';
            summaryBox.classList.add('hidden');
            if (allocationsBody.children.length === 0) {
                addAllocationRow();
            }
        } else {
            allocationsBody.innerHTML = '';
        }
    }

    splitToggle.addEventListener('change', () => setSplitMode(splitToggle.checked));
    addAllocationRowBtn.addEventListener('click', () => addAllocationRow());
    amountInput.addEventListener('input', recalcAllocationsTotal);

    if (existingAllocations.length) {
        splitToggle.checked = true;
        setSplitMode(true);
        allocationsBody.innerHTML = '';
        existingAllocations.forEach(a => addAllocationRow(a));
    }

    if (clientSelect.value) {
        loadInvoices(initialInvoiceId);
    }
})();
</script>
@endsection
