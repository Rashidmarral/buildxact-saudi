@extends('layouts.app')

@section('title', isset($voucher) ? __('Edit Payment Voucher') : __('New Payment Voucher'))

@section('content')
@php
    $prefillExpense = $prefillExpense ?? null;
@endphp
<div class="mb-2">
    <h2 class="text-lg font-semibold text-slate-900">{{ isset($voucher) ? __('Edit Payment Voucher') : __('New Payment Voucher') }}</h2>
    <p class="text-sm text-slate-500 mt-1">{{ __('Create a clear voucher with the amount, party, and payment details in one place.') }}</p>
</div>

<form method="POST" action="{{ isset($voucher) ? route('app.payment-vouchers.update', $voucher) : route('app.payment-vouchers.store') }}">
    @csrf
    @if (isset($voucher))
        @method('PUT')
    @endif

    <div class="flex items-center justify-between my-6">
        <a href="{{ isset($voucher) ? route('app.payment-vouchers.show', $voucher) : route('app.payment-vouchers.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">&larr; {{ __('Back') }}</a>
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

            <div id="panel-customer" class="party-panel hidden mb-4">
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Customer') }}</label>
                <select name="client_id" id="client_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('Select a customer') }}</option>
                    @foreach ($clients as $client)
                        <option value="{{ $client->id }}" @selected(old('client_id', $voucher->client_id ?? request()->query('client_id')) == $client->id)>{{ $client->display_name }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-slate-400">{{ __('For refunds paid back to a customer.') }}</p>
            </div>

            <div id="panel-employee" class="party-panel hidden mb-4">
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Employee') }}</label>
                <select name="employee_id" id="employee_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('Select an employee') }}</option>
                    @foreach ($employees as $employee)
                        <option value="{{ $employee->id }}" @selected(old('employee_id', $voucher->employee_id ?? null) == $employee->id)>{{ $employee->full_name }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-slate-400">{{ __('A cash advance to this employee — see Reports → Employee Advances for who still owes what.') }}</p>
            </div>

            <div id="panel-supplier" class="party-panel hidden space-y-4 mb-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Supplier') }}</label>
                    <select name="supplier_id" id="supplier_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('Select a supplier') }}</option>
                        @foreach ($suppliers as $supplier)
                            <option value="{{ $supplier->id }}" @selected(old('supplier_id', $voucher->supplier_id ?? null) == $supplier->id)>{{ $supplier->display_name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Apply to bill (optional)') }}</label>
                    <select name="bill_id" id="bill_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('None') }}</option>
                    </select>
                    <p class="mt-1 text-xs text-slate-400">{{ __('Selecting a bill fills in the amount and item details below — you can still edit them.') }}</p>
                </div>
                <div id="bill-summary" class="hidden rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs">
                    <div class="flex items-center justify-between font-semibold text-slate-700">
                        <span id="bill-summary-number"></span>
                        <span id="bill-summary-date"></span>
                    </div>
                    <ul id="bill-summary-items" class="mt-2 space-y-0.5 text-slate-500"></ul>
                    <div class="mt-2 pt-2 border-t border-slate-200 flex items-center justify-between text-slate-700">
                        <span>{{ __('Total') }}: <span id="bill-summary-total" class="font-semibold"></span></span>
                        <span>{{ __('Balance due') }}: <span id="bill-summary-balance" class="font-semibold"></span></span>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Related expense (optional)') }}</label>
                    <select name="expense_id" id="expense_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('None') }}</option>
                        @foreach ($expenses as $expense)
                            <option value="{{ $expense->id }}" data-project-id="{{ $expense->project_id }}" @selected(old('expense_id', $voucher->expense_id ?? ($prefillExpense->id ?? null)) == $expense->id)>{{ $expense->vendor_name }} — {{ \App\Support\Money::format($expense->amount) }} ({{ $expense->expense_date->format('Y-m-d') }})</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Party name (Arabic)') }}</label>
                    <input type="text" name="party_name_ar" id="party_name_ar" value="{{ old('party_name_ar', $voucher->party_name_ar ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Party name (English)') }}</label>
                    <input type="text" name="payee_name" id="payee_name" value="{{ old('payee_name', $voucher->payee_name ?? ($prefillExpense->vendor_name ?? request()->query('payee_name', ''))) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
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
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Credit Account (Money Out)') }}</label>
                        <select name="bank_account_id" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('Select an account') }}</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}" @selected(old('bank_account_id', $voucher->bank_account_id ?? null) == $account->id)>{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Debit Account (optional)') }}</label>
                        <select name="counter_account_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('Automatic') }}</option>
                            @foreach ($glAccounts as $gl)
                                <option value="{{ $gl->id }}" @selected(old('counter_account_id', $voucher->counter_account_id ?? ($prefillExpense ? null : request()->query('counter_account_id'))) == $gl->id)>{{ $gl->label() }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-400">{{ __('Leave on Automatic to post against Accounts Payable / Operating Expenses as usual.') }}</p>
                    </div>
                </div>
                <div class="sm:col-span-2">
                    <label class="flex items-start gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="settles_opening_balance" value="1" @checked(old('settles_opening_balance')) class="mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <span>{{ __('Apply to the supplier\'s opening balance (carried-forward balance)') }}<span class="block text-xs text-slate-400">{{ __('Customer/supplier vouchers only — not combined with an invoice, bill or custom account.') }}</span></span>
                    </label>
                </div>
                <div class="sm:col-span-2">
                    <label class="flex items-start gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="is_customer_refund" value="1" @checked(old('is_customer_refund', request()->query('is_customer_refund'))) class="mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <span>{{ __('Customer refund (money paid back to a customer)') }}<span class="block text-xs text-slate-400">{{ __('Customers only. Debits the customer\'s receivable — clearing the credit left by a credit note or overpayment — instead of being booked as an expense.') }}</span></span>
                    </label>
                </div>
                @php
                    $refundDeposits = \App\Models\ReceiptVoucher::where('is_customer_deposit', true)->where('status', 'issued')->whereNotNull('client_id')
                        ->with('client:id,name')->get()
                        ->filter(fn ($d) => $d->depositRemaining($voucher->id ?? null) > 0.004 || (int) ($voucher->refunded_deposit_id ?? 0) === $d->id);
                @endphp
                @if ($refundDeposits->isNotEmpty())
                    <div class="sm:col-span-2" id="refund-deposit-row">
                        <label for="refunded_deposit_id" class="block text-xs font-semibold uppercase text-slate-500">{{ __('Return a customer deposit (optional)') }}</label>
                        <select name="refunded_deposit_id" id="refunded_deposit_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('Not a deposit — refund other credit') }}</option>
                            @foreach ($refundDeposits as $d)
                                <option value="{{ $d->id }}" data-client="{{ $d->client_id }}" @selected((int) old('refunded_deposit_id', $voucher->refunded_deposit_id ?? 0) === $d->id)>{{ $d->client?->name }} · {{ $d->voucher_number }} — {{ number_format($d->depositRemaining($voucher->id ?? null), 2) }} {{ __('available') }}</option>
                            @endforeach
                        </select>
                        @error('refunded_deposit_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                        <p class="mt-1 text-xs text-slate-400">{{ __('Pick the deposit this refund hands back, so it can no longer be applied to an invoice. Leave it empty to refund credit from a credit note or an overpayment.') }}</p>
                    </div>
                    <script>
                        (function () {
                            const client = document.getElementById('client_id'), deposit = document.getElementById('refunded_deposit_id');
                            if (!client || !deposit) return;
                            const filter = () => {
                                [...deposit.options].forEach(o => {
                                    o.hidden = !!o.dataset.client && o.dataset.client !== client.value;
                                    if (o.hidden && o.selected) deposit.value = '';
                                });
                            };
                            client.addEventListener('change', filter);
                            filter();
                        })();
                    </script>
                @endif
                <div class="sm:col-span-2">
                    <label class="flex items-start gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="is_supplier_advance" value="1" @checked(old('is_supplier_advance')) class="mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <span>{{ __('Supplier advance / prepayment (not an expense yet)') }}<span class="block text-xs text-slate-400">{{ __('Suppliers only, with no bill. Held as a debit on the supplier\'s account and shown on their statement instead of being booked to Operating Expenses. When their bill arrives, link this payment to it from the bill page.') }}</span></span>
                    </label>
                </div>
                @if (app(\App\Services\Features\FeatureAccessService::class)->enabled(auth()->user()->company, 'project_cash_flow'))
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Project (optional)') }}</label>
                        <select name="project_id" id="project_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                            <option value="">{{ __('None') }}</option>
                            @foreach ($projects as $project)
                                <option value="{{ $project->id }}" @selected(old('project_id', $voucher->project_id ?? null) == $project->id)>{{ $project->name }}</option>
                            @endforeach
                        </select>
                        <p class="mt-1 text-xs text-slate-400">{{ __('Tags this payment for the Project Cash Flow statement. Filled in automatically when the linked bill or expense already has a project.') }}</p>
                    </div>
                @endif
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Amount') }}</label>
                    <input type="number" step="0.01" min="0.01" name="amount" id="amount" value="{{ old('amount', $voucher->amount ?? ($prefillExpense ? $prefillExpense->gross_amount ?? ($prefillExpense->amount + $prefillExpense->vat_amount) : request()->query('amount', ''))) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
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
                    <p class="mt-1 text-xs text-slate-400">{{ __('This holds as a post-dated cheque until you mark it cleared once it actually leaves the bank.') }}</p>
                </div>
            </div>

            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    var methodSelect = document.getElementById('method');
                    var chequeFields = document.getElementById('cheque-fields');
                    methodSelect.addEventListener('change', function () {
                        chequeFields.style.display = methodSelect.value === 'cheque' ? '' : 'none';
                    });
                });
            </script>

            <div class="mt-6">
                <h4 class="font-semibold text-slate-900">{{ __('Additional details') }}</h4>
                <p class="text-xs text-slate-500 mt-1 mb-3">{{ __('Add a reference or description to make the transaction easier to find later.') }}</p>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Reference') }}</label>
                <input type="text" name="reference" placeholder="{{ __('e.g. IBAN, transaction ID, cheque number') }}" value="{{ old('reference', $voucher->reference ?? '') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <p class="mt-1 text-xs text-slate-400">{{ __('For an online bank transfer, note the recipient\'s IBAN/account or the transfer\'s transaction ID here so it\'s easy to match against the bank statement later.') }}</p>
                <label class="block text-xs font-semibold uppercase text-slate-500 mt-4">{{ __('For') }}</label>
                <textarea name="notes" id="notes" rows="2" placeholder="{{ __('What is this payment for? e.g. a service or product description.') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $voucher->notes ?? request()->query('notes', '')) }}</textarea>
                <p class="mt-1 text-xs text-slate-400">{{ __('Printed on the voucher next to "For".') }}</p>
                <label class="block text-xs font-semibold uppercase text-slate-500 mt-4">{{ __('For (Arabic)') }}</label>
                <textarea name="notes_ar" id="notes_ar" dir="rtl" rows="2" placeholder="{{ __('Arabic description, if different from the "For" text above.') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes_ar', $voucher->notes_ar ?? '') }}</textarea>
                <p class="mt-1 text-xs text-slate-400">{{ __('Printed next to "وذلك مقابل". Leave blank to reuse the English text.') }}</p>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6 mt-6"
         x-data="{
            lines: {{ old('lines') ? json_encode(old('lines')) : json_encode(($voucher ?? null)?->lines->map(fn ($l) => ['account_id' => $l->account_id, 'amount' => $l->amount, 'description' => $l->description])->values() ?? []) }},
            addLine() { this.lines.push({ account_id: '', amount: '', description: '' }); },
            removeLine(index) { this.lines.splice(index, 1); },
         }">
        <h3 class="font-semibold text-slate-900">{{ __('Additional entries (optional)') }}</h3>
        <p class="text-xs text-slate-500 mt-1 mb-4">{{ __('Other amounts that left the same bank account in this same transaction — e.g. a bank service charge and the VAT on it — each posted to its own account. The amount above stays exactly what was paid to the party; these are added on top of it.') }}</p>

        <template x-for="(line, index) in lines" :key="index">
            <div class="grid sm:grid-cols-[1fr_140px_1fr_auto] gap-3 items-start mb-3">
                <div>
                    <select :name="`lines[${index}][account_id]`" x-model="line.account_id" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('Select account') }}</option>
                        @foreach ($glAccounts as $gl)
                            <option value="{{ $gl->id }}">{{ $gl->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <input type="number" step="0.01" min="0.01" :name="`lines[${index}][amount]`" x-model="line.amount" placeholder="{{ __('Amount') }}" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <input type="text" :name="`lines[${index}][description]`" x-model="line.description" placeholder="{{ __('Description (optional)') }}" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <button type="button" @click="removeLine(index)" class="rounded-lg border border-slate-200 p-2 text-slate-500 hover:border-red-300 hover:text-red-600">
                    @include('partials.icon', ['name' => 'trash', 'class' => 'h-4 w-4'])
                </button>
            </div>
        </template>

        <button type="button" @click="addLine()" class="mt-1 rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-brand-300">{{ __('+ Add entry') }}</button>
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
    const initialBillId = {{ old('bill_id', $voucher->bill_id ?? '') ? (int) old('bill_id', $voucher->bill_id) : 'null' }};
    const currentBill = @json($currentBill ?? null);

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
        });
        Object.entries(panels).forEach(([key, el]) => el.classList.toggle('hidden', key !== tab));
    }

    tabs.forEach(btn => btn.addEventListener('click', () => activate(btn.dataset.tab)));
    activate(typeInput.value || 'manual');

    function fillPartyFields(data) {
        if (!data) return;
        document.getElementById('party_name_ar').value = data.name_ar || '';
        document.getElementById('payee_name').value = data.name || '';
        document.getElementById('party_vat_number').value = data.vat_number || '';
        document.getElementById('party_phone').value = data.phone || '';
        document.getElementById('party_email').value = data.email || '';
        document.getElementById('party_address').value = data.address || '';
    }

    const clientSelect = document.getElementById('client_id');
    clientSelect.addEventListener('change', () => fillPartyFields(clientsData[clientSelect.value]));

    const supplierSelect = document.getElementById('supplier_id');
    supplierSelect.addEventListener('change', () => fillPartyFields(suppliersData[supplierSelect.value]));

    const employeeSelect = document.getElementById('employee_id');
    employeeSelect.addEventListener('change', () => fillPartyFields(employeesData[employeeSelect.value]));

    const billSelect = document.getElementById('bill_id');
    const amountInput = document.getElementById('amount');
    const notesInput = document.getElementById('notes');
    const summaryBox = document.getElementById('bill-summary');
    const summaryNumber = document.getElementById('bill-summary-number');
    const summaryDate = document.getElementById('bill-summary-date');
    const summaryItems = document.getElementById('bill-summary-items');
    const summaryTotal = document.getElementById('bill-summary-total');
    const summaryBalance = document.getElementById('bill-summary-balance');
    let billsById = {};

    function addBillOption(bill) {
        if (billsById[bill.id]) return;
        billsById[bill.id] = bill;
        const opt = document.createElement('option');
        opt.value = bill.id;
        // A bill already settled to zero (or less) can still be
        // selected — e.g. to correct a misallocated voucher, or to
        // attach one more real transfer discovered after the fact —
        // the "(fully paid)" suffix is just so it's obvious why its
        // balance reads SAR 0.00 instead of hiding it from the list.
        const settled = parseFloat(bill.balance) <= 0;
        opt.textContent = bill.bill_number + ' — SAR ' + bill.balance + (settled ? ' ' + @json(__('(fully paid)')) : '');
        billSelect.appendChild(opt);
    }

    function loadBills(preselectId) {
        billSelect.innerHTML = '<option value="">' + @json(__('None')) + '</option>';
        billsById = {};
        summaryBox.classList.add('hidden');
        if (!supplierSelect.value) return;
        fetch('{{ url('/app/suppliers') }}/' + supplierSelect.value + '/outstanding-bills')
            .then(r => r.json())
            .then(bills => {
                bills.forEach(addBillOption);
                // The bill currently linked to this voucher may already be
                // fully settled by this very payment and so be missing from
                // the outstanding list — keep it selectable regardless.
                if (currentBill && preselectId && String(currentBill.id) === String(preselectId)) {
                    addBillOption(currentBill);
                }
                if (preselectId && billsById[preselectId]) {
                    billSelect.value = preselectId;
                    applyBillSelection();
                }
            });
    }

    // If the module is off this element doesn't exist — every call below
    // is written to tolerate that (no project field to fill/lock at all).
    const projectSelect = document.getElementById('project_id');

    function applyProjectLock(projectId) {
        if (!projectSelect) return;
        if (projectId) {
            projectSelect.value = projectId;
            projectSelect.classList.add('pointer-events-none', 'bg-slate-100');
        } else {
            projectSelect.classList.remove('pointer-events-none', 'bg-slate-100');
        }
    }

    function applyBillSelection() {
        const bill = billsById[billSelect.value];
        if (!bill) {
            summaryBox.classList.add('hidden');
            applyProjectLock(null);
            return;
        }

        // A bill that already belongs to a project always wins — locks the
        // field so this voucher can never disagree with its bill about
        // which project the cash belongs to.
        applyProjectLock(bill.project_id);

        summaryBox.classList.remove('hidden');
        summaryNumber.textContent = bill.bill_number;
        summaryDate.textContent = bill.date;
        summaryTotal.textContent = 'SAR ' + bill.total;
        summaryBalance.textContent = 'SAR ' + bill.balance;
        summaryItems.innerHTML = '';
        bill.items.forEach(line => {
            const li = document.createElement('li');
            li.textContent = line.description + (line.quantity ? ' × ' + line.quantity : '');
            summaryItems.appendChild(li);
        });

        if (!amountInput.value) {
            amountInput.value = bill.balance.replace(/,/g, '');
        }
        if (!notesInput.value) {
            const itemList = bill.items.map(line => line.description).join(', ');
            notesInput.value = @json(__('Bill')) + ' ' + bill.bill_number + (itemList ? ' — ' + itemList : '');
        }
    }

    supplierSelect.addEventListener('change', () => loadBills());
    billSelect.addEventListener('change', () => applyBillSelection());
    if (supplierSelect.value) loadBills(initialBillId);

    const expenseSelect = document.getElementById('expense_id');
    if (expenseSelect) {
        expenseSelect.addEventListener('change', () => {
            // Only relevant while no bill is selected — a chosen bill's
            // project already takes precedence via applyBillSelection().
            if (billSelect.value) return;
            const projectId = expenseSelect.selectedOptions[0]?.dataset.projectId || null;
            applyProjectLock(projectId);
        });
    }
})();
</script>
@endsection
