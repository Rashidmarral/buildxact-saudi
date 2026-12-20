@extends('layouts.app')

@section('title', $expense->exists ? __('Edit Expense') : __('New Expense'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ $expense->exists ? __('Edit Expense') : __('New Expense') }}</h1>
        @if ($expense->exists && $expense->expense_number)
            <p class="text-sm text-slate-500 mt-1">{{ $expense->expense_number }}</p>
        @endif
    </div>
    <a href="{{ ($bankReconciliationId ?? null) ? route('app.bank-reconciliations.show', $bankReconciliationId) : route('app.expenses.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
</div>

@if ($bankStatementLineId ?? null)
    <div class="mb-4 rounded-lg border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-800">{{ __('Recording this expense will match it to the bank statement line you came from.') }}</div>
@endif

<form method="POST" action="{{ $expense->exists ? route('app.expenses.update', $expense) : route('app.expenses.store') }}" class="max-w-2xl bg-white rounded-xl border border-slate-100 p-6 space-y-5">
    @csrf
    @if ($expense->exists) @method('PUT') @endif
    @if ($bankStatementLineId ?? old('bank_statement_line_id'))
        <input type="hidden" name="bank_statement_line_id" value="{{ old('bank_statement_line_id', $bankStatementLineId ?? '') }}">
    @endif

    <h2 class="text-lg font-semibold text-slate-900">{{ $expense->exists ? __('Edit Expense') : __('New Expense') }}</h2>

    @if (! $expense->exists && ($ocrConfigured ?? false))
        <input type="hidden" id="csrf-token" value="{{ csrf_token() }}">
        <div class="rounded-lg border border-dashed border-brand-200 bg-brand-50 p-4">
            <label class="block text-sm font-semibold text-brand-800 mb-1">{{ __('Scan a receipt') }}</label>
            <p class="text-xs text-brand-700 mb-2">{{ __('Upload a photo of the receipt and we\'ll try to fill in the amount, date, and vendor for you — review before saving.') }}</p>
            <input type="file" id="receipt-scan-input" accept="image/*" class="w-full text-sm">
            <p id="receipt-scan-status" class="text-xs text-brand-700 mt-2 hidden"></p>
        </div>
    @endif

    <div>
        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Expense date') }}</label>
        <input type="date" id="expense_date" name="expense_date" value="{{ old('expense_date', optional($expense->expense_date)->format('Y-m-d') ?? now()->toDateString()) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
    </div>

    <div class="grid sm:grid-cols-2 gap-4">
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Category') }}</label>
            <select name="expense_category_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('None') }}</option>
                @foreach ($categories as $category)
                    <option value="{{ $category->id }}" @selected(old('expense_category_id', $expense->expense_category_id) == $category->id)>{{ $category->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Vendor name') }}</label>
            <input type="text" id="vendor_name" name="vendor_name" value="{{ old('vendor_name', $expense->vendor_name) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
    </div>

    <div x-data="{ rows: @json(old('splits', $expense->exists ? $expense->splits->map(fn ($sp) => ['expense_category_id' => $sp->expense_category_id, 'gross_amount' => (string) $sp->gross_amount])->all() : [])), get on() { return this.rows.length > 0 }, total() { return this.rows.reduce((t, r) => t + (parseFloat(r.gross_amount) || 0), 0) }, gross() { return parseFloat(document.getElementById('gross_amount')?.value) || 0 } }" class="rounded-lg border border-slate-200 p-3">
        <label class="flex items-center gap-2 text-sm text-slate-700">
            <input type="checkbox" :checked="on" @change="$event.target.checked ? rows = [{expense_category_id: '', gross_amount: ''}, {expense_category_id: '', gross_amount: ''}] : rows = []">
            {{ __('Split this receipt across several categories') }}
        </label>
        <template x-if="on">
            <div class="mt-3 space-y-2">
                <template x-for="(row, i) in rows" :key="i">
                    <div class="flex items-center gap-2">
                        <select :name="`splits[${i}][expense_category_id]`" x-model="row.expense_category_id" class="w-full rounded-lg border border-slate-200 text-sm">
                            <option value="">{{ __('None') }}</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                            @endforeach
                        </select>
                        <input type="number" step="0.01" min="0.01" :name="`splits[${i}][gross_amount]`" x-model="row.gross_amount" placeholder="{{ __('Amount incl. VAT') }}" class="w-40 rounded-lg border border-slate-200 text-sm">
                        <button type="button" @click="rows.splice(i, 1)" x-show="rows.length > 2" class="text-xs text-rose-600">{{ __('Remove') }}</button>
                    </div>
                </template>
                <div class="flex items-center justify-between text-xs">
                    <button type="button" @click="rows.push({expense_category_id: '', gross_amount: ''})" x-show="rows.length < 10" class="font-medium text-brand-600">+ {{ __('Add category') }}</button>
                    <span :class="Math.abs(total() - gross()) < 0.005 ? 'text-emerald-600' : 'text-rose-600'">{{ __('Split total') }}: <span x-text="total().toFixed(2)"></span> / <span x-text="gross().toFixed(2)"></span></span>
                </div>
                @error('splits')<p class="text-sm text-rose-600">{{ $message }}</p>@enderror
            </div>
        </template>
    </div>

    <div class="grid sm:grid-cols-2 gap-4">
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Financial account') }}</label>
            <select name="bank_account_id" id="bank_account_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500" @disabled(old('paid_by_owner', $expense->paid_by_owner))>
                <option value="" @selected(! old('bank_account_id', $expense->bank_account_id))>{{ __('Unpaid (record as payable)') }}</option>
                @foreach ($bankAccounts as $account)
                    <option value="{{ $account->id }}" @selected(old('bank_account_id', $expense->bank_account_id) == $account->id)>{{ $account->name }}</option>
                @endforeach
            </select>
            <p class="text-xs text-slate-400 mt-1">{{ __('Leave unpaid to settle later with a payment voucher.') }}</p>
            <label class="mt-2 flex items-center gap-2 text-xs text-slate-600">
                <input type="checkbox" id="paid_by_owner" name="paid_by_owner" value="1" @checked(old('paid_by_owner', $expense->paid_by_owner))>
                {{ __('I paid this personally — the company owes me back') }}
            </label>
            <div class="mt-2">
                <label class="flex items-center gap-2 text-xs text-slate-600">
                    <input type="checkbox" id="paid_from_custody" value="1" @checked(old('employee_id', $expense->employee_id))>
                    {{ __('Paid out of an employee\'s own cash advance (petty cash already given to them)') }}
                </label>
                <select name="employee_id" id="employee_id" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500" @disabled(! old('employee_id', $expense->employee_id))>
                    <option value="">{{ __('— Select employee —') }}</option>
                    @foreach ($employees as $employee)
                        <option value="{{ $employee->id }}" @selected(old('employee_id', $expense->employee_id) == $employee->id)>{{ $employee->full_name }}</option>
                    @endforeach
                </select>
                <p class="text-xs text-slate-400 mt-1">{{ __('This settles against that employee\'s outstanding advance instead of a bank/cash account — that cash already left the company when the advance itself was paid out.') }}</p>
            </div>
        </div>
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Expense account') }}</label>
            <select name="account_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('Default operating expenses') }}</option>
                @foreach ($glAccounts as $account)
                    <option value="{{ $account->id }}" @selected(old('account_id', $expense->account_id) == $account->id)>{{ $account->label() }}</option>
                @endforeach
            </select>
        </div>
    </div>

    <div class="grid sm:grid-cols-2 gap-4">
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Gross amount (incl. VAT)') }}</label>
            <input type="number" step="0.01" min="0.01" id="gross_amount" name="gross_amount" value="{{ old('gross_amount', $expense->gross_amount ?? ($expense->exists ? $expense->amount + $expense->vat_amount : '')) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Tax category') }}</label>
            <select id="tax_category" name="tax_category" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="standard_15" data-rate="15" @selected(old('tax_category', $expense->tax_category ?? 'standard_15') === 'standard_15')>{{ __('Standard rated 15%') }}</option>
                <option value="zero_rated" data-rate="0" @selected(old('tax_category', $expense->tax_category) === 'zero_rated')>{{ __('Zero rated') }}</option>
                <option value="exempt" data-rate="0" @selected(old('tax_category', $expense->tax_category) === 'exempt')>{{ __('Exempt') }}</option>
            </select>
        </div>
    </div>

    <p class="text-xs text-slate-500">{{ __('Net amount') }}: <span id="net-preview" class="font-semibold text-slate-700">{{ \App\Support\Money::format(0) }}</span> &middot; {{ __('VAT') }}: <span id="vat-preview" class="font-semibold text-slate-700">{{ \App\Support\Money::format(0) }}</span></p>

    <div>
        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Reference') }}</label>
        <input type="text" name="reference" value="{{ old('reference', $expense->reference) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
    </div>

    <div>
        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Description') }}</label>
        <textarea id="description" name="description" rows="4" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('description', $expense->description) }}</textarea>
    </div>

    @if ($projects->isNotEmpty())
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Project (optional)') }}</label>
            <select name="project_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('None') }}</option>
                @foreach ($projects as $project)
                    <option value="{{ $project->id }}" @selected(old('project_id', $expense->project_id) == $project->id)>{{ $project->code }} - {{ $project->name }}</option>
                @endforeach
            </select>
        </div>
    @endif

    @include('user.partials.cost-centre-select', ['selected' => $expense->cost_center_id, 'caps' => true, 'required' => (bool) auth()->user()->company->cost_center_required_on_expenses])

    @if (app(\App\Services\Features\FeatureAccessService::class)->enabled(auth()->user()->company, 'machinery_equipment') && $machinery->isNotEmpty())
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Machinery (optional)') }}</label>
            <select name="machinery_asset_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('None') }}</option>
                @foreach ($machinery as $asset)
                    <option value="{{ $asset->id }}" @selected(old('machinery_asset_id', $expense->machinery_asset_id) == $asset->id)>{{ $asset->name }} ({{ $asset->asset_code }})</option>
                @endforeach
            </select>
            <p class="mt-1 text-xs text-slate-400">{{ __('Tags this fuel/maintenance/wage cost to a specific machine, e.g. one deployed on the project above.') }}</p>
        </div>
    @endif

    @if (app(\App\Services\Features\FeatureAccessService::class)->enabled(auth()->user()->company, 'machinery_equipment') && $hireInContracts->isNotEmpty())
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Hired equipment (optional)') }}</label>
            <select name="machinery_hire_in_contract_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <option value="">{{ __('None') }}</option>
                @foreach ($hireInContracts as $contract)
                    <option value="{{ $contract->id }}" @selected(old('machinery_hire_in_contract_id', $expense->machinery_hire_in_contract_id) == $contract->id)>{{ $contract->contract_number }} — {{ $contract->equipment_description }} ({{ $contract->supplierDisplayName() }})</option>
                @endforeach
            </select>
            <p class="mt-1 text-xs text-slate-400">{{ __('Tags this cost to equipment hired in from an external supplier — e.g. fuel you paid directly, or the supplier\'s billed amount.') }}</p>
        </div>
    @endif

    <button type="submit" class="w-full rounded-lg bg-brand-800 px-6 py-3 font-semibold text-white hover:bg-brand-900">{{ __('Save') }}</button>
</form>

@if ($expense->exists)
<div class="max-w-2xl bg-white rounded-xl border border-slate-100 p-6 mt-6">
    <h3 class="font-semibold text-slate-900 mb-3">{{ __('Attachments') }}</h3>
    <form method="POST" action="{{ route('app.expenses.attachments.store', $expense) }}" enctype="multipart/form-data" class="mb-4">
        @csrf
        <input type="file" name="file" required class="text-sm">
        <button type="submit" class="ms-2 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-slate-300">{{ __('Upload') }}</button>
    </form>
    <p class="text-xs text-slate-400 mb-3">{{ __('The real bill, receipt, or invoice behind this expense — kept for your year-end audit.') }}</p>
    @forelse ($expense->attachments as $attachment)
        <div class="flex items-center justify-between py-2 border-b border-slate-50 last:border-0">
            <a href="{{ \Illuminate\Support\Facades\Storage::url($attachment->path) }}" target="_blank" class="text-sm text-brand-700 hover:underline">{{ $attachment->original_name }}</a>
            <span class="flex items-center gap-3">
                <span class="text-xs text-slate-400">{{ $attachment->humanSize() }}</span>
                <form method="POST" action="{{ route('app.expenses.attachments.destroy', [$expense, $attachment]) }}" data-confirm="{{ __('Remove this attachment?') }}">
                    @csrf @method('DELETE')
                    <button type="submit" class="text-xs text-red-600 hover:underline">{{ __('Remove') }}</button>
                </form>
            </span>
        </div>
    @empty
        <p class="text-sm text-slate-400">{{ __('No attachments yet.') }}</p>
    @endforelse
</div>
@endif

<script>
(function () {
    const CURRENCY_SYMBOL = '{{ \App\Support\Money::symbol() }}';
    const gross = document.getElementById('gross_amount');
    const taxCategory = document.getElementById('tax_category');
    const netPreview = document.getElementById('net-preview');
    const vatPreview = document.getElementById('vat-preview');

    function recalc() {
        const g = parseFloat(gross.value) || 0;
        const rate = parseFloat(taxCategory.selectedOptions[0]?.dataset.rate || 0);
        const vat = Math.round((g * rate / (100 + rate)) * 100) / 100;
        const net = Math.round((g - vat) * 100) / 100;
        netPreview.textContent = CURRENCY_SYMBOL + ' ' + net.toFixed(2);
        vatPreview.textContent = CURRENCY_SYMBOL + ' ' + vat.toFixed(2);
    }

    gross.addEventListener('input', recalc);
    taxCategory.addEventListener('change', recalc);
    recalc();

    const paidByOwner = document.getElementById('paid_by_owner');
    const bankAccountSelect = document.getElementById('bank_account_id');
    const paidFromCustody = document.getElementById('paid_from_custody');
    const employeeSelect = document.getElementById('employee_id');

    function syncPaidFrom() {
        bankAccountSelect.disabled = paidByOwner.checked || paidFromCustody.checked;
        employeeSelect.disabled = ! paidFromCustody.checked;
        if (paidByOwner.checked || paidFromCustody.checked) {
            bankAccountSelect.value = '';
        }
        if (! paidFromCustody.checked) {
            employeeSelect.value = '';
        }
    }

    paidByOwner.addEventListener('change', () => {
        if (paidByOwner.checked) {
            paidFromCustody.checked = false;
        }
        syncPaidFrom();
    });

    paidFromCustody.addEventListener('change', () => {
        if (paidFromCustody.checked) {
            paidByOwner.checked = false;
        }
        syncPaidFrom();
    });

    const scanInput = document.getElementById('receipt-scan-input');
    if (scanInput) {
        const status = document.getElementById('receipt-scan-status');
        scanInput.addEventListener('change', async () => {
            const file = scanInput.files[0];
            if (! file) return;

            status.classList.remove('hidden');
            status.textContent = @json(__('Reading the receipt…'));

            const formData = new FormData();
            formData.append('file', file);

            try {
                const response = await fetch(@json(route('app.expenses.scan-receipt')), {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': document.getElementById('csrf-token').value, 'Accept': 'application/json' },
                    body: formData,
                });
                const result = await response.json();

                if (! result.success) {
                    status.textContent = result.error || @json(__("Couldn't read this receipt — fill in the details manually."));
                    return;
                }

                if (result.vendor_name) document.getElementById('vendor_name').value = result.vendor_name;
                if (result.date) document.getElementById('expense_date').value = result.date;
                if (result.amount) { gross.value = result.amount; recalc(); }
                status.textContent = @json(__('Filled in from the receipt — please review before saving.'));
            } catch (e) {
                status.textContent = @json(__("Couldn't read this receipt — fill in the details manually."));
            }
        });
    }
})();
</script>
@endsection
