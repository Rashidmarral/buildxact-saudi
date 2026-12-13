@extends('layouts.app')

@section('title', __('Settings'))

@section('content')
<div x-data="{ tab: 'company' }" class="max-w-4xl">

    <div class="flex items-start justify-between mb-6">
        <div>
            <h2 class="text-lg font-semibold text-slate-900">{{ __('Settings') }}</h2>
            <p class="text-sm text-slate-500 mt-1">{{ __('Company profile, security, integrations, and business rules.') }}</p>
        </div>
    </div>

    <div class="flex gap-1 border-b border-slate-200 mb-6 overflow-x-auto">
        @foreach ([
            'company' => __('Company'),
            'documents' => __('Documents'),
            'security' => __('Security'),
            'integrations' => __('Integrations'),
            'rules' => __('Business Rules'),
        ] as $key => $label)
            <button type="button" @click="tab = '{{ $key }}'"
                :class="tab === '{{ $key }}' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
                class="whitespace-nowrap px-4 py-2.5 text-sm font-semibold border-b-2 -mb-px transition-colors">{{ $label }}</button>
        @endforeach
    </div>

    {{-- ============ Company ============ --}}
    <div x-show="tab === 'company'" x-cloak>
        <form method="POST" action="{{ route('app.settings.update') }}" enctype="multipart/form-data" class="bg-white rounded-xl border border-slate-100 p-6 space-y-5">
            @csrf
            @method('PUT')

            <h3 class="font-semibold text-slate-900">{{ __('Company details') }}</h3>
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Company logo') }}</label>
                <div class="mt-1 flex items-center gap-4">
                    @if ($company->logo_path)
                        <img src="{{ Storage::url($company->logo_path) }}" alt="{{ __('Company logo') }}" class="h-14 w-14 rounded-lg object-cover border border-slate-200">
                        <a href="{{ Storage::url($company->logo_path) }}" target="_blank" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('View') }}</a>
                    @else
                        <div class="h-14 w-14 rounded-lg border border-dashed border-slate-200 flex items-center justify-center text-slate-300 text-xs">{{ __('No logo') }}</div>
                    @endif
                    <input type="file" name="logo" accept="image/*" class="text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-slate-600 hover:file:bg-slate-200">
                </div>
                <p class="mt-1 text-xs text-slate-400">{{ __('Used on invoices, quotations, and other documents when the active template shows the logo.') }}</p>
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Browser tab icon (favicon)') }}</label>
                <div class="mt-1 flex items-center gap-4">
                    @if ($company->favicon_path)
                        <img src="{{ Storage::url($company->favicon_path) }}" alt="{{ __('Favicon') }}" class="h-8 w-8 rounded border border-slate-200 object-contain bg-white">
                        <a href="{{ Storage::url($company->favicon_path) }}" target="_blank" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('View') }}</a>
                    @else
                        <div class="h-8 w-8 rounded border border-dashed border-slate-200 flex items-center justify-center text-slate-300 text-[10px]">{{ __('None') }}</div>
                    @endif
                    <input type="file" name="favicon" accept="image/png,image/x-icon,image/jpeg,image/webp" class="text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-slate-600 hover:file:bg-slate-200">
                </div>
                <p class="mt-1 text-xs text-slate-400">{{ __('Shown as your browser tab icon so your team can tell your account apart from other open tabs. Falls back to the platform icon when not set.') }}</p>
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Company stamp') }}</label>
                <div class="mt-1 flex items-center gap-4">
                    @if ($company->stamp_path)
                        <img src="{{ Storage::url($company->stamp_path) }}" alt="{{ __('Company stamp') }}" class="h-14 w-14 rounded-lg object-cover border border-slate-200">
                        <a href="{{ Storage::url($company->stamp_path) }}" target="_blank" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('View') }}</a>
                    @else
                        <div class="h-14 w-14 rounded-lg border border-dashed border-slate-200 flex items-center justify-center text-slate-300 text-xs">{{ __('No stamp') }}</div>
                    @endif
                    @if ($company->hasFeature('stamps'))
                        <input type="file" name="stamp" accept="image/*" class="text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-slate-600 hover:file:bg-slate-200">
                    @else
                        <span class="rounded-lg bg-amber-50 border border-amber-200 px-3 py-1.5 text-xs font-medium text-amber-700">{{ __('Not included in your current plan') }}</span>
                    @endif
                </div>
                <p class="mt-1 text-xs text-slate-400">{{ __('Shown on bills and purchase orders when uploaded.') }}</p>
                @if ($company->hasFeature('stamps'))
                    <div class="mt-3 max-w-xs">
                        <label class="block text-xs font-medium text-slate-500">{{ __('Stamp size on PDF') }}</label>
                        <select name="stamp_size" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                            <option value="" @selected(! $company->stamp_size)>{{ __('Default') }}</option>
                            <option value="100" @selected($company->stamp_size == 100)>{{ __('Small') }}</option>
                            <option value="140" @selected($company->stamp_size == 140)>{{ __('Medium') }}</option>
                            <option value="180" @selected($company->stamp_size == 180)>{{ __('Large') }}</option>
                            <option value="220" @selected($company->stamp_size == 220)>{{ __('Extra large') }}</option>
                        </select>
                        <p class="mt-1 text-xs text-slate-400">{{ __('Scales by width only, so a non-square stamp is never stretched.') }}</p>
                    </div>
                @endif
            </div>
            <div class="grid sm:grid-cols-2 gap-5">
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Company name') }}</label>
                    <input type="text" name="name" value="{{ old('name', $company->name) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Company name (Arabic)') }}</label>
                    <input type="text" name="name_ar" value="{{ old('name_ar', $company->name_ar) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('VAT number') }}</label>
                    <input type="text" name="vat_number" value="{{ old('vat_number', $company->vat_number) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('CR number') }}</label>
                    <input type="text" name="cr_number" value="{{ old('cr_number', $company->cr_number) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Alternative seller ID type') }}</label>
                    <select name="alternative_seller_id_type" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('None') }}</option>
                        <option value="commercial_registration" @selected(old('alternative_seller_id_type', $company->alternative_seller_id_type) === 'commercial_registration')>{{ __('Commercial registration') }}</option>
                        <option value="momra_license" @selected(old('alternative_seller_id_type', $company->alternative_seller_id_type) === 'momra_license')>{{ __('MOMRA license') }}</option>
                        <option value="mhrsd_license" @selected(old('alternative_seller_id_type', $company->alternative_seller_id_type) === 'mhrsd_license')>{{ __('MHRSD license') }}</option>
                        <option value="passport_number" @selected(old('alternative_seller_id_type', $company->alternative_seller_id_type) === 'passport_number')>{{ __('Passport number') }}</option>
                        <option value="gcc_id" @selected(old('alternative_seller_id_type', $company->alternative_seller_id_type) === 'gcc_id')>{{ __('GCC ID') }}</option>
                        <option value="other_id" @selected(old('alternative_seller_id_type', $company->alternative_seller_id_type) === 'other_id')>{{ __('Other ID') }}</option>
                    </select>
                    <p class="text-xs text-slate-400 mt-1">{{ __('Used only when no CR number is set.') }}</p>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Alternative seller ID') }}</label>
                    <input type="text" name="alternative_seller_id" value="{{ old('alternative_seller_id', $company->alternative_seller_id) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Email') }}</label>
                    <input type="email" name="email" value="{{ old('email', $company->email) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Phone') }}</label>
                    <input type="text" name="phone" value="{{ old('phone', $company->phone) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('City') }}</label>
                    <input type="text" name="city" value="{{ old('city', $company->city) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Invoice prefix') }}</label>
                    <input type="text" name="invoice_prefix" value="{{ old('invoice_prefix', $company->invoice_prefix) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Default payment terms (days)') }}</label>
                    <input type="number" min="0" max="365" name="default_payment_terms_days" value="{{ old('default_payment_terms_days', $company->default_payment_terms_days) }}" placeholder="30" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <p class="text-xs text-slate-400 mt-1">{{ __('Used to suggest a due date on new invoices — e.g. 30 for Net 30. A client can override this on their own record.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <label class="block text-sm font-medium text-slate-700">{{ __('Inventory costing method') }}</label>
                    <select name="inventory_costing_method" class="rounded-lg border border-slate-200">
                        <option value="standard" @selected(old('inventory_costing_method', $company->inventory_costing_method) === 'standard')>{{ __('Standard cost (the item\'s purchase price — you update it)') }}</option>
                        <option value="weighted_average" @selected(old('inventory_costing_method', $company->inventory_costing_method) === 'weighted_average')>{{ __('Weighted average (updates automatically when a bill receives stock)') }}</option>
                    </select>
                    <p class="text-xs text-slate-400">{{ __('With weighted average, each posted bill that receives stock blends its cost into the item\'s purchase price using the quantity already on hand, so cost of goods sold and stock value follow real purchase prices. It applies to bills posted from now on; it does not restate past sales.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <label class="block text-sm font-medium text-slate-700">{{ __('Overtime pay multiplier') }}</label>
                    <input type="number" step="0.05" min="1" max="5" name="overtime_multiplier" value="{{ old('overtime_multiplier', $company->overtime_multiplier ?? 1.5) }}" class="w-32 rounded-lg border border-slate-200">
                    <p class="text-xs text-slate-400">{{ __('Overtime is paid at the employee\'s hourly basic rate (basic salary ÷ 30 days ÷ 8 hours) times this multiplier. Saudi labour law sets 1.5 (150%).') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <label class="block text-sm font-medium text-slate-700">{{ __('Cash rounding tolerance (SAR)') }}</label>
                    <input type="number" step="0.01" min="0" max="5" name="rounding_tolerance" value="{{ old('rounding_tolerance', $company->rounding_tolerance) }}" class="w-32 rounded-lg border border-slate-200">
                    <p class="text-xs text-slate-400">{{ __('0 = off. When a customer pays slightly less than an invoice (e.g. 99.95 on 100.00), an invoice whose remaining balance is within this amount gets a one-click "Settle rounding difference" button that books the small difference to expenses and clears the invoice balance.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="line_discounts_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="line_discounts_enabled" value="1" class="rounded border-slate-300" @checked(old('line_discounts_enabled', $company->line_discounts_enabled))> {{ __('Allow a discount on each item line of invoices and quotations') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, every item line gets a discount box (a fixed amount per unit or a percentage), and the PDF shows the original price, the discount and the price charged for discounted lines. Documents that already have line discounts keep working if you switch this off.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="goods_receipts_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="goods_receipts_enabled" value="1" class="rounded border-slate-300" @checked(old('goods_receipts_enabled', $company->goods_receipts_enabled))> {{ __('Record goods receipts and match bills to them (3-way match)') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, you can record what arrived against a purchase order, and a bill raised from that order can only cover goods already received. Receipts do not post to the ledger or move stock; stock still arrives when the bill is posted.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="show_payment_terms" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="show_payment_terms" value="1" class="rounded border-slate-300" @checked(old('show_payment_terms', $company->show_payment_terms))> {{ __('Show a "Payment terms" selector (Net 15, Net 30, ...) on invoices') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When off, the selector is hidden and the due date still follows the client\'s payment terms, or the company default, and stays editable.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="price_lists_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="price_lists_enabled" value="1" class="rounded border-slate-300" @checked(old('price_lists_enabled', $company->price_lists_enabled))> {{ __('Use customer price lists (wholesale, VIP, ...)') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, an Items › Price Lists page appears, clients can be assigned a list, and invoices and quotations default to that list\'s price for the client. Leave it off to always use standard item prices.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-3">
                    <input type="hidden" name="auto_statements_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="auto_statements_enabled" value="1" class="rounded border-slate-300" @checked(old('auto_statements_enabled', $company->auto_statements_enabled))> {{ __('Email monthly statements automatically to clients who owe money') }}</label>
                    <div class="mt-2 flex items-center gap-2 text-sm text-slate-600">{{ __('Send on day') }} <input type="number" min="1" max="28" name="auto_statements_day" value="{{ old('auto_statements_day', $company->auto_statements_day ?? 1) }}" class="w-20 rounded-lg border border-slate-200"> {{ __('of each month (clients need an email on file)') }}</div>
                    <input type="hidden" name="late_fee_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="late_fee_enabled" value="1" class="rounded border-slate-300" @checked(old('late_fee_enabled', $company->late_fee_enabled))> {{ __('Charge a late payment fee on overdue invoices') }}</label>
                    <div class="grid sm:grid-cols-4 gap-3">
                        <select name="late_fee_type" class="rounded-lg border border-slate-200"><option value="fixed" @selected(old('late_fee_type', $company->late_fee_type) === 'fixed')>{{ __('Fixed amount') }}</option><option value="percent" @selected(old('late_fee_type', $company->late_fee_type) === 'percent')>{{ __('% of balance') }}</option></select>
                        <input type="number" step="0.01" min="0" name="late_fee_value" value="{{ old('late_fee_value', $company->late_fee_value) }}" placeholder="{{ __('Fee') }}" class="rounded-lg border border-slate-200">
                        <input type="number" min="0" max="365" name="late_fee_grace_days" value="{{ old('late_fee_grace_days', $company->late_fee_grace_days) }}" placeholder="{{ __('Grace days') }}" class="rounded-lg border border-slate-200">
                        <input type="number" step="0.01" min="0" max="100" name="late_fee_vat_rate" value="{{ old('late_fee_vat_rate', $company->late_fee_vat_rate) }}" placeholder="{{ __('VAT %') }}" class="rounded-lg border border-slate-200">
                    </div>
                    <p class="text-xs text-slate-400">{{ __('Once an invoice is overdue by the grace days, one DRAFT fee invoice is created for the client to review and send. Only one fee is ever raised per invoice.') }}</p>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Primary customer type') }}</label>
                    <select name="primary_customer_type" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="mixed" @selected(old('primary_customer_type', $company->primary_customer_type ?? 'mixed') === 'mixed')>{{ __('Mixed (both)') }}</option>
                        <option value="b2b" @selected(old('primary_customer_type', $company->primary_customer_type) === 'b2b')>{{ __('Businesses (B2B)') }}</option>
                        <option value="b2c" @selected(old('primary_customer_type', $company->primary_customer_type) === 'b2c')>{{ __('Individuals (B2C)') }}</option>
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-sm font-medium text-slate-700">{{ __('Address') }}</label>
                    <input type="text" name="address" value="{{ old('address', $company->address) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <p class="text-xs text-slate-400 mt-1">{{ __('Free-text address shown on printed documents. Fill in the National Address fields below for ZATCA compliance.') }}</p>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Default branch') }}</label>
                    <select name="default_branch_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('None — use company details') }}</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}" @selected(old('default_branch_id', $company->default_branch_id) == $branch->id)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Default bank account for invoices') }}</label>
                    <select name="default_bank_account_id" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('None') }}</option>
                        @foreach ($bankAccounts as $account)
                            <option value="{{ $account->id }}" @selected(old('default_bank_account_id', $company->default_bank_account_id) == $account->id)>{{ $account->name }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-slate-400 mt-1">{{ __('Shown on invoices so customers know where to pay.') }}</p>
                </div>
            </div>

            <h3 class="font-semibold text-slate-900 pt-2">{{ __('National Address (required for ZATCA)') }}</h3>
            <p class="text-xs text-slate-500 -mt-3">{{ __('The structured Saudi National Address ZATCA requires on every tax invoice — separate from the free-text address above.') }}</p>
            <div x-data="{
                checking: false,
                message: '',
                messageType: '',
                verify() {
                    const shortAddress = this.$refs.shortAddress.value.trim();
                    if (! shortAddress) { this.message = '{{ __('Enter a short address code first.') }}'; this.messageType = 'error'; return; }
                    this.checking = true; this.message = '';
                    fetch('{{ route('app.wathq.national-address') }}', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                        body: JSON.stringify({ short_address: shortAddress }),
                    })
                        .then(r => r.json().then(body => ({ ok: r.ok, body })))
                        .then(({ ok, body }) => {
                            this.checking = false;
                            if (! ok || ! body.success) { this.message = body.error || '{{ __('Could not verify this address.') }}'; this.messageType = 'error'; return; }
                            const data = body.data;
                            const form = this.$el.closest('form');
                            if (data.short_address) this.$refs.shortAddress.value = data.short_address;
                            if (data.building_number) form.querySelector('[name=building_number]').value = data.building_number;
                            if (data.street_name) form.querySelector('[name=street_name]').value = data.street_name;
                            if (data.district) form.querySelector('[name=district]').value = data.district;
                            if (data.postal_code) form.querySelector('[name=postal_code]').value = data.postal_code;
                            if (data.additional_number) form.querySelector('[name=additional_number]').value = data.additional_number;
                            if (data.city) form.querySelector('[name=city]').value = data.city;
                            this.message = '{{ __('Address verified via Wathq.') }}';
                            this.messageType = 'success';
                        })
                        .catch(() => { this.checking = false; this.message = '{{ __('Could not reach the Wathq verification service.') }}'; this.messageType = 'error'; });
                },
            }" class="space-y-3">
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Short address code') }}</label>
                    <div class="mt-1 flex gap-2 max-w-sm">
                        <input type="text" name="short_address" x-ref="shortAddress" maxlength="10" placeholder="RRRD2929" value="{{ old('short_address', $company->short_address) }}" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 uppercase">
                        <button type="button" @click="verify" :disabled="checking" class="shrink-0 whitespace-nowrap rounded-lg border border-slate-200 px-3 text-sm font-semibold text-slate-600 hover:border-brand-300 hover:text-brand-700 disabled:opacity-50">
                            <span x-show="! checking">{{ __('Verify address') }}</span>
                            <span x-show="checking" x-cloak>{{ __('Checking…') }}</span>
                        </button>
                    </div>
                    <p class="text-xs text-slate-400 mt-1">{{ __('The 4-letter, 4-digit code on your National Address certificate — fills in the fields below automatically.') }}</p>
                    <p x-show="message" x-cloak class="text-xs mt-1" :class="messageType === 'success' ? 'text-emerald-600' : 'text-red-600'" x-text="message"></p>
                </div>
                <div class="grid sm:grid-cols-2 gap-5">
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Building number') }}</label>
                        <input type="text" name="building_number" maxlength="20" value="{{ old('building_number', $company->building_number) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Street name') }}</label>
                        <input type="text" name="street_name" value="{{ old('street_name', $company->street_name) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('District') }}</label>
                        <input type="text" name="district" value="{{ old('district', $company->district) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Postal code') }}</label>
                        <input type="text" name="postal_code" maxlength="20" value="{{ old('postal_code', $company->postal_code) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-slate-700">{{ __('Additional number') }}</label>
                        <input type="text" name="additional_number" maxlength="20" value="{{ old('additional_number', $company->additional_number) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <p class="text-xs text-slate-400 mt-1">{{ __('The 4-digit unique number completing your National Address.') }}</p>
                    </div>
                </div>
            </div>

            <h3 class="font-semibold text-slate-900 pt-2">{{ __('Number formatting') }}</h3>
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Negative numbers') }}</label>
                <select name="negative_number_format" id="negative_number_format" class="mt-1 w-full max-w-xs rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="minus" @selected(old('negative_number_format', $company->negative_number_format ?? 'minus') === 'minus')>{{ __('Show as -101,600') }}</option>
                    <option value="parentheses" @selected(old('negative_number_format', $company->negative_number_format) === 'parentheses')>{{ __('Show as (101,600)') }}</option>
                </select>
                <p class="text-xs text-slate-400 mt-2">{{ __('Preview:') }} <span id="format-preview" class="font-mono font-medium text-slate-600"></span></p>
            </div>
            <div>
                <label class="block text-sm font-medium text-slate-700">{{ __('Rounding mode') }}</label>
                <select name="rounding_mode" class="mt-1 w-full max-w-xs rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <option value="half_up" @selected(old('rounding_mode', $company->rounding_mode ?? 'half_up') === 'half_up')>{{ __('Half up (recommended)') }}</option>
                    <option value="half_even" @selected(old('rounding_mode', $company->rounding_mode) === 'half_even')>{{ __('Half even (banker\'s)') }}</option>
                    <option value="always_up" @selected(old('rounding_mode', $company->rounding_mode) === 'always_up')>{{ __('Always up') }}</option>
                    <option value="always_down" @selected(old('rounding_mode', $company->rounding_mode) === 'always_down')>{{ __('Always down') }}</option>
                </select>
                <p class="text-xs text-slate-400 mt-1">{{ __('How a line\'s VAT and total round to :decimals decimal places. Applies to new or edited lines going forward — already-saved documents keep the figures they were calculated with.', ['decimals' => 2]) }}</p>
            </div>

            <h3 class="font-semibold text-slate-900 pt-2">{{ __('Regional preferences') }}</h3>
            <p class="text-sm text-slate-500 -mt-2">{{ __('Overrides the platform-wide defaults for your company only. Leave on "Platform default" to follow whatever the platform is currently set to.') }}</p>
            <div class="grid sm:grid-cols-4 gap-4">
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Date format') }}</label>
                    <select name="date_format" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('Platform default') }}</option>
                        @foreach (['d/m/Y', 'm/d/Y', 'Y-m-d', 'd-m-Y'] as $format)
                            <option value="{{ $format }}" @selected(old('date_format', $company->date_format) === $format)>{{ \Illuminate\Support\Carbon::now()->format($format) }} ({{ $format }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Time format') }}</label>
                    <select name="time_format" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('Platform default') }}</option>
                        <option value="24h" @selected(old('time_format', $company->time_format) === '24h')>{{ __('24-hour') }} (14:30)</option>
                        <option value="12h" @selected(old('time_format', $company->time_format) === '12h')>{{ __('12-hour') }} (2:30 PM)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Fiscal year start') }}</label>
                    <select name="fiscal_year_start" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('Platform default') }}</option>
                        @foreach ([1=>__('January'),2=>__('February'),3=>__('March'),4=>__('April'),5=>__('May'),6=>__('June'),7=>__('July'),8=>__('August'),9=>__('September'),10=>__('October'),11=>__('November'),12=>__('December')] as $num => $label)
                            <option value="{{ $num }}" @selected((int) old('fiscal_year_start', $company->fiscal_year_start) === $num)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <label class="mt-2 flex items-start gap-2 text-sm text-slate-600">
                        <input type="hidden" name="document_numbering_resets_yearly" value="0">
                        <input type="checkbox" name="document_numbering_resets_yearly" value="1" @checked(old('document_numbering_resets_yearly', $company->document_numbering_resets_yearly)) class="mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                        <span>{{ __('Reset invoice/quotation/credit note/debit note/prepayment numbers to 00001 each fiscal year, with the year embedded in the number (e.g. INV-:year-00001).', ['year' => now()->year]) }}</span>
                    </label>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Books start date') }}</label>
                    <input type="date" name="books_start_date" value="{{ old('books_start_date', $company->books_start_date?->toDateString()) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <p class="mt-1 text-xs text-slate-500">{{ __('The date your company\'s records in this system actually begin — not "fiscal year start" above, which is only the month your fiscal year repeats on. Leave blank if unsure. Once set, reports like VAT Returns won\'t show periods before this date as overdue.') }}</p>
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('VAT filing frequency') }}</label>
                    <select name="vat_filing_frequency" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="quarterly" @selected(old('vat_filing_frequency', $company->vat_filing_frequency) === 'quarterly')>{{ __('Quarterly') }}</option>
                        <option value="monthly" @selected(old('vat_filing_frequency', $company->vat_filing_frequency) === 'monthly')>{{ __('Monthly') }}</option>
                    </select>
                    <p class="text-xs text-slate-400 mt-1">{{ __('ZATCA requires quarterly filing for most businesses; monthly only applies above the revenue threshold ZATCA sets for large taxpayers.') }}</p>
                </div>
            </div>

            <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2.5 font-semibold text-white hover:bg-brand-700">{{ __('Save settings') }}</button>
        </form>

        <div class="mt-6 bg-white rounded-xl border border-slate-100 p-6 flex items-center justify-between">
            <div>
                <h3 class="font-semibold text-slate-900">{{ __('Branches') }}</h3>
                <p class="text-sm text-slate-500">
                    @if ($company->default_branch_id)
                        {{ __('Default branch:') }} {{ $company->defaultBranch()?->name }}
                    @else
                        {{ __('No branches yet — your company details are used on new documents.') }}
                    @endif
                </p>
            </div>
            <a href="{{ route('app.branches.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Manage branches') }}</a>
        </div>
    </div>

    {{-- ============ Documents ============ --}}
    <div x-show="tab === 'documents'" x-cloak>
        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h3 class="font-semibold text-slate-900">{{ __('Company documents') }}</h3>
            <p class="text-sm text-slate-500 mt-1">{{ __('Keep copies of your commercial registration, VAT certificate, and other compliance documents on file — useful for your own records and when applying for ZATCA onboarding.') }}</p>

            @if ($documents->isNotEmpty())
                <ul class="mt-4 divide-y divide-slate-50">
                    @foreach ($documents as $document)
                        <li class="flex items-center justify-between py-3 text-sm">
                            <div class="flex items-center gap-3">
                                @include('partials.icon', ['name' => 'clipboard', 'class' => 'h-5 w-5 text-slate-400 shrink-0'])
                                <div>
                                    <p class="font-medium text-slate-800">{{ __(\App\Http\Controllers\User\SettingsController::DOCUMENT_TYPES[$document->document_type] ?? $document->document_type) }}</p>
                                    <p class="text-xs text-slate-400">
                                        {{ $document->original_name }} &middot; {{ $document->humanSize() }}
                                        @if ($document->expiry_date)
                                            &middot;
                                            <span class="{{ $document->isExpired() ? 'text-red-600 font-semibold' : ($document->isExpiringSoon() ? 'text-amber-600 font-semibold' : '') }}">
                                                {{ __('Expires') }}: {{ $document->expiry_date->format('Y-m-d') }}
                                                @if ($document->isExpired())
                                                    ({{ __('expired') }})
                                                @elseif ($document->isExpiringSoon())
                                                    ({{ __('expiring soon') }})
                                                @endif
                                            </span>
                                        @endif
                                    </p>
                                </div>
                            </div>
                            <div class="flex items-center gap-3">
                                <a href="{{ Storage::url($document->path) }}" target="_blank" class="text-brand-700 hover:underline font-medium">{{ __('View') }}</a>
                                <form method="POST" action="{{ route('app.settings.documents.destroy', $document) }}" data-confirm="{{ __('Remove this document?') }}">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="text-red-600 hover:underline font-medium">{{ __('Remove') }}</button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="mt-4 text-sm text-slate-400">{{ __('No documents uploaded yet.') }}</p>
            @endif

            <form method="POST" action="{{ route('app.settings.documents.store') }}" enctype="multipart/form-data" class="mt-5 pt-5 border-t border-slate-100 grid sm:grid-cols-3 gap-3 items-end">
                @csrf
                <div>
                    <label class="block text-xs font-medium text-slate-500">{{ __('Document type') }}</label>
                    <select name="document_type" required class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        @foreach (\App\Http\Controllers\User\SettingsController::DOCUMENT_TYPES as $value => $label)
                            <option value="{{ $value }}">{{ __($label) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500">{{ __('Expiry date (optional)') }}</label>
                    <input type="date" name="expiry_date" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500">{{ __('File (PDF or image)') }}</label>
                    <input type="file" name="file" accept=".pdf,image/*" required class="mt-1 w-full text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-slate-600 hover:file:bg-slate-200">
                </div>
                <div class="sm:col-span-3">
                    <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Upload document') }}</button>
                </div>
            </form>
        </div>
    </div>

    {{-- ============ Security ============ --}}
    <div x-show="tab === 'security'" x-cloak class="space-y-6">
        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h3 class="font-semibold text-slate-900">{{ __('Change password') }}</h3>
            <p class="text-sm text-slate-500 mt-1">{{ __('Update the password you use to log in to your account.') }}</p>
            <form method="POST" action="{{ route('app.settings.password') }}" class="mt-4 space-y-4 max-w-md">
                @csrf
                @method('PUT')
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Current password') }}</label>
                    <input type="password" name="current_password" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('New password') }}</label>
                    <input type="password" name="password" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Confirm new password') }}</label>
                    <input type="password" name="password_confirmation" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2.5 font-semibold text-white hover:bg-brand-700">{{ __('Update password') }}</button>
            </form>
        </div>

        <div class="bg-white rounded-xl border border-slate-100 p-6 flex items-center justify-between">
            <div>
                <h3 class="font-semibold text-slate-900">{{ __('Two-factor authentication') }}</h3>
                <p class="text-sm text-slate-500 mt-1">
                    @if (auth()->user()->hasTwoFactorEnabled())
                        <span class="inline-flex items-center gap-1.5 text-emerald-700 font-medium">
                            @include('partials.icon', ['name' => 'check-circle', 'class' => 'h-4 w-4'])
                            {{ __('Enabled') }}
                        </span>
                    @else
                        {{ __('Require a code from an authenticator app when signing in.') }}
                    @endif
                </p>
            </div>
            <a href="{{ route('app.settings.two-factor') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">
                {{ auth()->user()->hasTwoFactorEnabled() ? __('Manage') : __('Set up') }}
            </a>
        </div>

        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h3 class="font-semibold text-slate-900">{{ __('Active sessions') }}</h3>
            <p class="text-sm text-slate-500 mt-1">{{ __('Devices currently signed in to your account.') }}</p>

            @if (is_null($sessions))
                <p class="mt-4 text-sm text-slate-400">{{ __('Session listing is not available in this environment.') }}</p>
            @else
                <div class="mt-4 divide-y divide-slate-100">
                    @foreach ($sessions as $session)
                        <div class="py-3 flex items-center justify-between gap-4">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-slate-800">
                                    {{ $session->device }}
                                    @if ($session->is_current_device)
                                        <span class="ml-1 inline-flex items-center rounded-full bg-brand-50 px-2 py-0.5 text-xs font-semibold text-brand-700">{{ __('This device') }}</span>
                                    @endif
                                </p>
                                <p class="text-xs text-slate-400 mt-0.5">
                                    {{ $session->ip_address ?? __('Unknown IP') }} &middot; {{ __('Last active :time', ['time' => $session->last_active->diffForHumans()]) }}
                                </p>
                            </div>
                            @unless ($session->is_current_device)
                                <form method="POST" action="{{ route('app.settings.sessions.destroy', $session->id) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="shrink-0 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-red-300 hover:text-red-600">{{ __('Log out') }}</button>
                                </form>
                            @endunless
                        </div>
                    @endforeach
                </div>

                @if ($sessions->count() > 1)
                    <form method="POST" action="{{ route('app.settings.sessions.logout-others') }}" class="mt-5 pt-5 border-t border-slate-100 space-y-3 max-w-sm">
                        @csrf
                        <label class="block text-sm font-medium text-slate-700">{{ __('Confirm your password to log out other devices') }}</label>
                        <input type="password" name="current_password" required placeholder="{{ __('Current password') }}" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        @error('sessions_current_password')
                            <p class="text-xs text-red-600">{{ $message }}</p>
                        @enderror
                        <button type="submit" class="rounded-lg border border-red-200 px-4 py-2 text-sm font-semibold text-red-600 hover:bg-red-50">{{ __('Log out of all other sessions') }}</button>
                    </form>
                @endif
            @endif
        </div>
    </div>

    {{-- ============ Integrations ============ --}}
    <div x-show="tab === 'integrations'" x-cloak class="grid sm:grid-cols-2 gap-4">
        @foreach ([
            ['title' => __('API tokens'), 'desc' => __('Generate personal access tokens to use the Daftari API from your own scripts and integrations.'), 'route' => 'app.settings.api-tokens'],
            ['title' => __('Webhooks'), 'desc' => __('Notify your own systems when invoices are created, sent, or paid.'), 'route' => 'app.settings.webhooks.index'],
            ['title' => __('Payment gateways'), 'desc' => __('Let clients pay your invoices online with mada, cards, Apple Pay, or STC Pay.'), 'route' => 'app.settings.payment-gateways'],
            ['title' => __('WhatsApp'), 'desc' => __('Send invoices to clients over WhatsApp using your own WhatsApp Business account.'), 'route' => 'app.settings.whatsapp'],
            ['title' => __('SMS'), 'desc' => __('Send invoices and reminders to clients over SMS using your own Unifonic account.'), 'route' => 'app.settings.sms'],
            ['title' => __('Email'), 'desc' => __('Send invoices, quotations, statements, and reminders from your own email address and domain.'), 'route' => 'app.settings.mail'],
        ] as $card)
            <div class="bg-white rounded-xl border border-slate-100 p-6 flex flex-col justify-between">
                <div>
                    <h3 class="font-semibold text-slate-900">{{ $card['title'] }}</h3>
                    <p class="text-sm text-slate-500 mt-1">{{ $card['desc'] }}</p>
                </div>
                <a href="{{ route($card['route']) }}" class="mt-4 inline-flex self-start rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Manage') }}</a>
            </div>
        @endforeach
    </div>

    {{-- ============ Business Rules ============ --}}
    <div x-show="tab === 'rules'" x-cloak class="grid sm:grid-cols-2 gap-4">
        @foreach ([
            ['title' => __('Tax rates'), 'desc' => __('The VAT rates available on invoice, bill, and quotation lines.'), 'route' => 'app.tax-rates.index'],
            ['title' => __('Withholding tax'), 'desc' => __('Rate categories applied when paying non-resident suppliers.'), 'route' => 'app.wht-rates.index'],
            ['title' => __('Approvals'), 'desc' => __('Require sign-off on purchase orders or expenses above a set amount.'), 'route' => 'app.settings.approvals'],
            ['title' => __('Custom fields'), 'desc' => __('Add your own fields to clients, suppliers, and items.'), 'route' => 'app.settings.custom-fields.index'],
            ['title' => __('Barcode & SKU'), 'desc' => __('Auto-generate SKUs with your own prefix, and set the barcode length the Generate button uses.'), 'route' => 'app.settings.barcode-sku'],
            ['title' => __('Payment Modes'), 'desc' => __('Map each POS/restaurant/repair-shop tender type to its own GL account, and add new tender types beyond cash and card.'), 'route' => 'app.settings.payment-modes.index'],
        ] as $card)
            <div class="bg-white rounded-xl border border-slate-100 p-6 flex flex-col justify-between">
                <div>
                    <h3 class="font-semibold text-slate-900">{{ $card['title'] }}</h3>
                    <p class="text-sm text-slate-500 mt-1">{{ $card['desc'] }}</p>
                </div>
                <a href="{{ route($card['route']) }}" class="mt-4 inline-flex self-start rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Manage') }}</a>
            </div>
        @endforeach
    </div>
</div>

<script>
(function () {
    const select = document.getElementById('negative_number_format');
    const preview = document.getElementById('format-preview');
    function update() {
        preview.textContent = select.value === 'parentheses' ? '(101,600)' : '-101,600';
    }
    select.addEventListener('change', update);
    update();
})();
</script>
@endsection
