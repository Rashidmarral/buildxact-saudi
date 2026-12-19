@extends('layouts.app')

@section('title', $supplier->exists ? __('Edit Supplier') : __('New Supplier'))

@section('content')
<form method="POST" action="{{ $supplier->exists ? route('app.suppliers.update', $supplier) : route('app.suppliers.store') }}" class="space-y-6">
    @csrf
    @if ($supplier->exists) @method('PUT') @endif
    @include('user.partials.duplicate-party-warning', ['routeName' => 'app.suppliers.edit'])

    <div class="grid lg:grid-cols-2 gap-6">
        <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-5">
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500 mb-2">{{ __('Type') }}</label>
                <div class="flex items-center gap-6">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                        <input type="radio" name="type" value="individual" @checked(old('type', $supplier->type) === 'individual') class="text-brand-600 focus:ring-brand-500">
                        {{ __('Individual') }}
                    </label>
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                        <input type="radio" id="type-company" name="type" value="company" @checked(old('type', $supplier->type ?? 'company') === 'company') class="text-brand-600 focus:ring-brand-500">
                        {{ __('Company') }}
                    </label>
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Code') }}</label>
                <input type="text" name="supplier_code" value="{{ old('supplier_code', $supplier->supplier_code) }}" placeholder="{{ __('Auto-generated if left blank') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            </div>

            <div>
                <label id="name-label" class="block text-xs font-semibold uppercase text-slate-500">{{ __('Company name') }}</label>
                <input type="text" name="name" value="{{ old('name', $supplier->name) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            </div>
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Name (Arabic)') }}</label>
                <input type="text" name="name_ar" value="{{ old('name_ar', $supplier->name_ar) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Tax ID') }}</label>
                <input type="text" name="vat_number" value="{{ old('vat_number', $supplier->vat_number) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            </div>

            <div x-data="{
                checking: false,
                message: '',
                messageType: '',
                verify() {
                    const crNumber = this.$refs.crNumber.value.trim();
                    if (! crNumber) { this.message = '{{ __('Enter a CR number first.') }}'; this.messageType = 'error'; return; }
                    this.checking = true; this.message = '';
                    fetch('{{ route('app.wathq.commercial-registration') }}', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                        body: JSON.stringify({ cr_number: crNumber }),
                    })
                        .then(r => r.json().then(body => ({ ok: r.ok, body })))
                        .then(({ ok, body }) => {
                            this.checking = false;
                            if (! ok || ! body.success) { this.message = body.error || '{{ __('Could not verify this CR number.') }}'; this.messageType = 'error'; return; }
                            const data = body.data;
                            const form = this.$el.closest('form');
                            if (data.cr_number) this.$refs.crNumber.value = data.cr_number;
                            if (data.name) form.querySelector('[name=name]').value = data.name;
                            if (data.name_ar) form.querySelector('[name=name_ar]').value = data.name_ar;
                            this.message = '{{ __('Verified via Wathq.') }}' + (data.status ? ' ' + data.status : '');
                            this.messageType = 'success';
                        })
                        .catch(() => { this.checking = false; this.message = '{{ __('Could not reach the Wathq verification service.') }}'; this.messageType = 'error'; });
                },
            }">
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Company registration number') }}</label>
                <div class="mt-1 flex gap-2">
                    <input type="text" name="cr_number" x-ref="crNumber" value="{{ old('cr_number', $supplier->cr_number) }}" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <button type="button" @click="verify" :disabled="checking" class="shrink-0 whitespace-nowrap rounded-lg border border-slate-200 px-3 text-sm font-semibold text-slate-600 hover:border-brand-300 hover:text-brand-700 disabled:opacity-50">
                        <span x-show="! checking">{{ __('Verify via Wathq') }}</span>
                        <span x-show="checking" x-cloak>{{ __('Checking…') }}</span>
                    </button>
                </div>
                <p x-show="message" x-cloak class="text-xs mt-1" :class="messageType === 'success' ? 'text-emerald-600' : 'text-red-600'" x-text="message"></p>
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Payment terms (days)') }}</label>
                <input type="number" min="0" max="365" name="payment_terms_days" value="{{ old('payment_terms_days', $supplier->payment_terms_days) }}" placeholder="{{ __('Not set') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <p class="text-xs text-slate-500 mt-1">{{ __('How many days this supplier gives you to pay. It fills the due date when you pick them on a new bill.') }}</p>
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Credit limit') }}</label>
                <input type="number" step="0.01" min="0" name="credit_limit" value="{{ old('credit_limit', $supplier->credit_limit) }}" placeholder="{{ __('No limit') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <p class="text-xs text-slate-500 mt-1">{{ __('The most this supplier lets you owe them. You are warned when a posted bill takes you over it.') }}</p>
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Initial balance') }}</label>
                <input type="number" step="0.01" name="initial_balance" value="{{ old('initial_balance', $supplier->initial_balance ?? 0) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <label class="block text-sm font-medium text-slate-700 mt-2">{{ __('Balance as of') }}</label>
                <input type="date" name="initial_balance_date" value="{{ old('initial_balance_date', optional($supplier->initial_balance_date)->format('Y-m-d')) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                <p class="text-xs text-slate-500 mt-1">{{ __("Carried-forward balance (positive = you owe them). Posted to the ledger against Owner's Equity as of this date.") }}</p>
            </div>

            <div>
                <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                    <input type="checkbox" name="is_non_resident" value="1" @checked(old('is_non_resident', ! ($supplier->is_resident ?? true))) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                    {{ __('Non-resident (subject to Saudi withholding tax)') }}
                </label>
                <p class="text-xs text-slate-400 mt-1">{{ __('Bills from this supplier can withhold tax before payment, using the categories set under Business Rules.') }}</p>
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Notes') }}</label>
                <textarea name="notes" rows="3" placeholder="{{ __('Optional notes') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('notes', $supplier->notes) }}</textarea>
            </div>

            <div class="grid sm:grid-cols-2 gap-5">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Lead source') }}</label>
                    <input type="text" name="lead_source" list="supplier-lead-source-options" value="{{ old('lead_source', $supplier->lead_source) }}" placeholder="{{ __('e.g. Referral, Website, Cold call') }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <datalist id="supplier-lead-source-options">
                        <option value="{{ __('Referral') }}">
                        <option value="{{ __('Website') }}">
                        <option value="{{ __('Cold call') }}">
                        <option value="{{ __('Social media') }}">
                        <option value="{{ __('Trade show') }}">
                    </datalist>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Next follow-up date') }}</label>
                    <input type="date" name="next_follow_up_date" value="{{ old('next_follow_up_date', optional($supplier->next_follow_up_date)->format('Y-m-d')) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>

            @if ($supplier->exists)
                <div class="flex items-center justify-between rounded-lg border border-slate-200 px-4 py-3">
                    <p class="text-sm text-slate-500">
                        {{ __('Last contacted') }}:
                        <span class="font-medium text-slate-700">{{ $supplier->last_contacted_at ? $supplier->last_contacted_at->format('Y-m-d H:i') : __('Never') }}</span>
                    </p>
                    <button type="submit" form="supplier-log-contact-form" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:border-brand-300">{{ __('Log contact now') }}</button>
                </div>
            @endif
        </div>

        <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-5">
            <h3 class="font-semibold text-slate-900">{{ __('Contact details') }}</h3>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Contact name') }}</label>
                <input type="text" name="contact_name" value="{{ old('contact_name', $supplier->contact_name) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            </div>

            <div>
                <p class="block text-xs font-semibold uppercase text-slate-500 mb-2">{{ __('This contact includes') }}</p>
                <div class="flex items-center gap-6 text-sm text-slate-700">
                    <label class="flex items-center gap-2"><input type="checkbox" id="include-phone" checked class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">{{ __('Phone') }}</label>
                    <label class="flex items-center gap-2"><input type="checkbox" id="include-email" checked class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">{{ __('Email address') }}</label>
                    <label class="flex items-center gap-2"><input type="checkbox" id="include-address" checked class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">{{ __('Address') }}</label>
                </div>
            </div>

            <div id="section-phone" class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Phone') }}</label>
                    <input type="text" name="phone" value="{{ old('phone', $supplier->phone) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Mobile') }}</label>
                    <input type="text" name="mobile" value="{{ old('mobile', $supplier->mobile) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>

            <div id="section-email">
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Email address') }}</label>
                <input type="email" name="email" value="{{ old('email', $supplier->email) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            </div>

            <div id="section-address" class="space-y-4">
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
                                if (data.street_name || data.building_number) {
                                    form.querySelector('[name=address_line_1]').value = [data.street_name, data.building_number ? '{{ __('Building') }} ' + data.building_number : ''].filter(Boolean).join(', ');
                                }
                                if (data.district) form.querySelector('[name=district]').value = data.district;
                                if (data.city) form.querySelector('[name=city]').value = data.city;
                                if (data.postal_code) form.querySelector('[name=postal_code]').value = data.postal_code;
                                if (data.additional_number) form.querySelector('[name=additional_number]').value = data.additional_number;
                                this.message = '{{ __('Address verified via Wathq.') }}';
                                this.messageType = 'success';
                            })
                            .catch(() => { this.checking = false; this.message = '{{ __('Could not reach the Wathq verification service.') }}'; this.messageType = 'error'; });
                    },
                }">
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Short address code') }}</label>
                    <div class="mt-1 flex gap-2">
                        <input type="text" name="short_address" x-ref="shortAddress" maxlength="10" placeholder="RRRD2929" value="{{ old('short_address', $supplier->short_address) }}" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500 uppercase">
                        <button type="button" @click="verify" :disabled="checking" class="shrink-0 whitespace-nowrap rounded-lg border border-slate-200 px-3 text-sm font-semibold text-slate-600 hover:border-brand-300 hover:text-brand-700 disabled:opacity-50">
                            <span x-show="! checking">{{ __('Verify address') }}</span>
                            <span x-show="checking" x-cloak>{{ __('Checking…') }}</span>
                        </button>
                    </div>
                    <p x-show="message" x-cloak class="text-xs mt-1" :class="messageType === 'success' ? 'text-emerald-600' : 'text-red-600'" x-text="message"></p>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Address line 1') }}</label>
                    <input type="text" name="address_line_1" value="{{ old('address_line_1', $supplier->address_line_1) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Address line 2') }}</label>
                    <input type="text" name="address_line_2" value="{{ old('address_line_2', $supplier->address_line_2) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('District') }}</label>
                        <input type="text" name="district" value="{{ old('district', $supplier->district) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('City') }}</label>
                        <input type="text" name="city" value="{{ old('city', $supplier->city) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Postal code') }}</label>
                        <input type="text" name="postal_code" value="{{ old('postal_code', $supplier->postal_code) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('State') }}</label>
                        <input type="text" name="state" value="{{ old('state', $supplier->state) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Additional number') }}</label>
                    <input type="text" name="additional_number" maxlength="20" value="{{ old('additional_number', $supplier->additional_number) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Country') }}</label>
                    <input type="text" name="country" value="{{ old('country', $supplier->country ?: ($supplier->exists ? '' : \App\Support\Countries::name(\App\Models\Setting::get('general_default_country')))) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>
        </div>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 p-6">
        <h3 class="font-semibold text-slate-900 mb-4">{{ __('Additional contacts') }}</h3>
        <div id="contacts-body" class="space-y-3"></div>
        <button type="button" id="add-contact" class="mt-3 text-sm font-semibold text-brand-700 hover:underline">{{ __('+ Add new contact') }}</button>
    </div>

    @include('partials.custom-fields')

    <div class="flex gap-3">
        <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2.5 font-semibold text-white hover:bg-brand-700">{{ __('Save') }}</button>
        <a href="{{ route('app.suppliers.index') }}" class="rounded-lg border border-slate-200 px-6 py-2.5 font-semibold text-slate-600 hover:border-slate-300">{{ __('Cancel') }}</a>
    </div>
</form>

@if ($supplier->exists)
<div class="mt-4 rounded-2xl border border-slate-200/70 bg-white p-4 shadow-sm">
    <p class="mb-2 text-sm font-semibold text-slate-700">{{ __('Tags') }}</p>
    @include('partials.tags', ['model' => $supplier])
</div>
@endif


@if ($supplier->exists)
    <form id="supplier-log-contact-form" method="POST" action="{{ route('app.suppliers.log-contact', $supplier) }}" class="hidden">
        @csrf
    </form>
@endif

<script>
(function () {
    const body = document.getElementById('contacts-body');
    let index = 0;
    const esc = (v) => String(v).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

    function addRow(name = '', phone = '', email = '') {
        const i = index++;
        const row = document.createElement('div');
        row.className = 'grid grid-cols-12 gap-3 items-center';
        row.innerHTML = `
            <input type="text" name="contacts[${i}][name]" placeholder="${@json(__('Name'))}" value="${esc(name)}" class="col-span-4 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            <input type="text" name="contacts[${i}][phone]" placeholder="${@json(__('Phone'))}" value="${esc(phone)}" class="col-span-3 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            <input type="email" name="contacts[${i}][email]" placeholder="${@json(__('Email'))}" value="${esc(email)}" class="col-span-4 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
            <button type="button" class="col-span-1 text-slate-400 hover:text-red-600" data-remove>&times;</button>
        `;
        row.querySelector('[data-remove]').addEventListener('click', () => row.remove());
        body.appendChild(row);
    }

    document.getElementById('add-contact').addEventListener('click', () => addRow());
    const existing = @json($supplier->exists ? $supplier->contacts()->get(['name', 'phone', 'email']) : []);
    existing.forEach(c => addRow(c.name || '', c.phone || '', c.email || ''));
})();
(function () {
    const nameLabel = document.getElementById('name-label');
    const companyText = @json(__('Company name'));
    const individualText = @json(__('Individual name'));

    document.querySelectorAll('input[name="type"]').forEach(radio => {
        radio.addEventListener('change', () => {
            nameLabel.textContent = radio.value === 'individual' && radio.checked ? individualText : companyText;
        });
    });

    function bindToggle(checkboxId, sectionId) {
        const checkbox = document.getElementById(checkboxId);
        const section = document.getElementById(sectionId);

        function sync() {
            section.classList.toggle('hidden', ! checkbox.checked);
            section.querySelectorAll('input').forEach(input => {
                if (! checkbox.checked) {
                    input.dataset.hiddenValue = input.value;
                    input.value = '';
                } else if (input.dataset.hiddenValue) {
                    input.value = input.dataset.hiddenValue;
                }
            });
        }

        checkbox.addEventListener('change', sync);
        sync();
    }

    bindToggle('include-phone', 'section-phone');
    bindToggle('include-email', 'section-email');
    bindToggle('include-address', 'section-address');
})();
</script>
@if (isset($supplier) && $supplier->exists)
    @php($ratings = $supplier->ratings()->with('rater')->latest('rated_on')->latest('id')->take(10)->get())
    <div class="mt-8 bg-white rounded-xl border border-slate-100 p-6 max-w-3xl">
        <h2 class="text-sm font-semibold text-slate-900 mb-1">{{ __('Supplier rating') }}</h2>
        <p class="text-xs text-slate-400 mb-4">{{ __('Score this supplier from 1 (poor) to 5 (excellent) after a delivery or a period of dealing with them. The average appears on the suppliers list.') }}@if ($supplier->averageRating() !== null) {{ __('Current average: :avg / 5.', ['avg' => number_format($supplier->averageRating(), 1)]) }}@endif</p>
        @if ($errors->has('rating'))<p class="text-sm text-red-600 mb-2">{{ $errors->first('rating') }}</p>@endif
        <form method="POST" action="{{ route('app.suppliers.ratings.store', $supplier) }}" class="grid grid-cols-2 sm:grid-cols-5 gap-3 items-end">
            @csrf
            @foreach (['quality' => __('Quality'), 'delivery' => __('Delivery'), 'price' => __('Price'), 'service' => __('Service')] as $key => $label)
                <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ $label }}</label>
                    <select name="{{ $key }}" required class="mt-1 w-full rounded-lg border border-slate-200">@foreach ([5, 4, 3, 2, 1] as $n)<option value="{{ $n }}">{{ $n }}</option>@endforeach</select></div>
            @endforeach
            <div class="col-span-2 sm:col-span-5"><input name="comment" maxlength="500" placeholder="{{ __('Comment (optional)') }}" class="w-full rounded-lg border border-slate-200"></div>
            <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Add rating') }}</button>
        </form>
        @if ($ratings->isNotEmpty())
            <table class="w-full text-sm mt-5"><thead><tr class="text-left text-slate-500"><th class="py-1">{{ __('Date') }}</th><th>{{ __('Quality') }}</th><th>{{ __('Delivery') }}</th><th>{{ __('Price') }}</th><th>{{ __('Service') }}</th><th>{{ __('Avg') }}</th><th>{{ __('Comment') }}</th><th></th></tr></thead><tbody>
            @foreach ($ratings as $r)
                <tr class="border-t border-slate-50"><td class="py-1">{{ $r->rated_on->format('Y-m-d') }}</td><td>{{ $r->quality }}</td><td>{{ $r->delivery }}</td><td>{{ $r->price }}</td><td>{{ $r->service }}</td><td class="font-medium">{{ number_format($r->average(), 1) }}</td><td class="text-slate-500">{{ $r->comment }}</td>
                    <td><form method="POST" action="{{ route('app.suppliers.ratings.destroy', [$supplier, $r]) }}" data-confirm="{{ __('Delete this rating?') }}">@csrf @method('DELETE')<button class="text-xs text-red-600">✕</button></form></td></tr>
            @endforeach</tbody></table>
        @endif
    </div>
@endif
@endsection
