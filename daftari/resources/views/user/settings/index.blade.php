@extends('layouts.app')

@section('title', __('Settings'))

@section('content')
<div x-data="{
    section: 'profile',
    valid: ['profile','address','sales','features','regional','branches','documents','security','integrations','rules'],
    init() {
        const saved = (location.hash || '').slice(1) || sessionStorage.getItem('settings.section');
        if (saved && this.valid.includes(saved)) this.section = saved;
    },
    go(key) {
        this.section = key;
        sessionStorage.setItem('settings.section', key);
        history.replaceState(null, '', '#' + key);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    },
}" class="max-w-6xl">

    <div class="mb-6">
        <h2 class="text-xl font-bold text-slate-900">{{ __('Settings') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Company profile, security, integrations, and business rules.') }}</p>
    </div>

    <div class="flex flex-col lg:flex-row gap-8">
    <nav class="lg:w-60 lg:shrink-0" aria-label="{{ __('Settings sections') }}">
        <div class="lg:sticky lg:top-4 flex lg:flex-col gap-1 overflow-x-auto lg:overflow-visible pb-2 lg:pb-0">
            <div class="hidden lg:block px-3 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400 first:pt-0">{{ __('Company') }}</div>
            <button type="button" @click="go('profile')" :class="section === 'profile' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 21h19.5M3.75 3v18m16.5-18v18M6.75 6.75h3v3h-3zm0 6h3v3h-3zm7.5-6h3v3h-3zm0 6h3v3h-3z"/></svg>
                <span>{{ __('Profile & branding') }}</span>
            </button>
            <button type="button" @click="go('address')" :class="section === 'address' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 11-6 0 3 3 0 016 0zM19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z"/></svg>
                <span>{{ __('National address') }}</span>
            </button>
            <button type="button" @click="go('sales')" :class="section === 'sales' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 14.25l6-6m4.5-3.493V21.75l-3.75-1.5-3.75 1.5-3.75-1.5-3.75 1.5V4.757c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0111.186 0c1.1.128 1.907 1.077 1.907 2.185z"/></svg>
                <span>{{ __('Sales & invoicing') }}</span>
            </button>
            <button type="button" @click="go('features')" :class="section === 'features' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z"/></svg>
                <span>{{ __('Features & automation') }}</span>
            </button>
            <button type="button" @click="go('regional')" :class="section === 'regional' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9.004 9.004 0 008.716-6.747M12 21a9.004 9.004 0 01-8.716-6.747M12 21c2.485 0 4.5-4.03 4.5-9S14.485 3 12 3m0 18c-2.485 0-4.5-4.03-4.5-9S9.515 3 12 3m0 0a8.997 8.997 0 017.843 4.582M12 3a8.997 8.997 0 00-7.843 4.582m15.686 0A11.953 11.953 0 0112 10.5c-2.998 0-5.74-1.1-7.843-2.918m15.686 0A8.959 8.959 0 0121 12c0 .778-.099 1.533-.284 2.253m0 0A17.919 17.919 0 0112 16.5c-3.162 0-6.133-.815-8.716-2.247m0 0A9.015 9.015 0 013 12c0-1.605.42-3.113 1.157-4.418"/></svg>
                <span>{{ __('Formatting & regional') }}</span>
            </button>
            <button type="button" @click="go('branches')" :class="section === 'branches' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 21v-7.5a.75.75 0 01.75-.75h3a.75.75 0 01.75.75V21m-4.5 0H2.36m11.14 0H18m0 0h3.64m-1.39 0V9.349m-16.5 11.65V9.35m0 0a3.001 3.001 0 003.75-.615A2.993 2.993 0 009.75 9.75c.896 0 1.7-.393 2.25-1.016a2.993 2.993 0 002.25 1.016c.896 0 1.7-.393 2.25-1.016a3.001 3.001 0 003.75.614m-16.5 0a3.004 3.004 0 01-.621-4.72L4.318 3.44A1.5 1.5 0 015.378 3h13.243a1.5 1.5 0 011.06.44l1.19 1.189a3 3 0 01-.621 4.72m-13.5 8.65h3.75a.75.75 0 00.75-.75V13.5a.75.75 0 00-.75-.75H6.75a.75.75 0 00-.75.75v3.75c0 .415.336.75.75.75z"/></svg>
                <span>{{ __('Branches') }}</span>
            </button>
            <div class="hidden lg:block px-3 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400 first:pt-0">{{ __('Records') }}</div>
            <button type="button" @click="go('documents')" :class="section === 'documents' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"/></svg>
                <span>{{ __('Documents') }}</span>
            </button>
            <div class="hidden lg:block px-3 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400 first:pt-0">{{ __('Account') }}</div>
            <button type="button" @click="go('security')" :class="section === 'security' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/></svg>
                <span>{{ __('Security') }}</span>
            </button>
            <div class="hidden lg:block px-3 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400 first:pt-0">{{ __('Connect') }}</div>
            <button type="button" @click="go('integrations')" :class="section === 'integrations' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 011.242 7.244l-4.5 4.5a4.5 4.5 0 01-6.364-6.364l1.757-1.757m13.35-.622l1.757-1.757a4.5 4.5 0 00-6.364-6.364l-4.5 4.5a4.5 4.5 0 001.242 7.244"/></svg>
                <span>{{ __('Integrations') }}</span>
            </button>
            <button type="button" @click="go('rules')" :class="section === 'rules' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M10.5 6h9.75M10.5 6a1.5 1.5 0 11-3 0m3 0a1.5 1.5 0 10-3 0M3.75 6H7.5m3 12h9.75m-9.75 0a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m-3.75 0H7.5m9-6h3.75m-3.75 0a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m-9.75 0h9.75"/></svg>
                <span>{{ __('Business Rules') }}</span>
            </button>
        </div>
    </nav>

        <div class="min-w-0 flex-1">
        <form x-on:invalid.capture="const p = $event.target.closest('[data-section]'); if (p) go(p.dataset.section)" method="POST" action="{{ route('app.settings.update') }}" enctype="multipart/form-data" class="space-y-6">
            @csrf
            @method('PUT')
            <section data-section="profile" x-show="section === 'profile'" x-cloak class="bg-white rounded-2xl border border-slate-100 shadow-sm">
                <header class="px-6 py-5 border-b border-slate-100">
                    <h3 class="text-base font-semibold text-slate-900">{{ __('Profile & branding') }}</h3>
                    <p class="text-sm text-slate-500 mt-0.5">{{ __('Your legal identity, logo and contact details as they appear on documents.') }}</p>
                </header>
                <div class="p-6 space-y-5">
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
                    <p class="mt-1 text-xs text-slate-500">{{ __('When a customer replies to an invoice, quotation or statement you email from Daftari, the reply goes to this address.') }}</p>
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
</div>
                </div>
            </section>
            <section data-section="address" x-show="section === 'address'" x-cloak class="bg-white rounded-2xl border border-slate-100 shadow-sm">
                <header class="px-6 py-5 border-b border-slate-100">
                    <h3 class="text-base font-semibold text-slate-900">{{ __('National address') }}</h3>
                    <p class="text-sm text-slate-500 mt-0.5">{{ __('The structured Saudi National Address ZATCA requires on every tax invoice.') }}</p>
                </header>
                <div class="p-6 space-y-5">
            <p class="text-xs text-slate-500 mb-1">{{ __('The structured Saudi National Address ZATCA requires on every tax invoice — separate from the free-text address above.') }}</p>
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

                </div>
            </section>
            <section data-section="sales" x-show="section === 'sales'" x-cloak class="bg-white rounded-2xl border border-slate-100 shadow-sm">
                <header class="px-6 py-5 border-b border-slate-100">
                    <h3 class="text-base font-semibold text-slate-900">{{ __('Sales & invoicing') }}</h3>
                    <p class="text-sm text-slate-500 mt-0.5">{{ __('Numbering, payment terms and where customers pay you.') }}</p>
                </header>
                <div class="p-6 space-y-5">
<div class="grid sm:grid-cols-2 gap-5">
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Invoice prefix') }}</label>
                    <input type="text" name="invoice_prefix" value="{{ old('invoice_prefix', $company->invoice_prefix) }}" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Default payment terms (days)') }}</label>
                    <input type="number" min="0" max="365" name="default_payment_terms_days" value="{{ old('default_payment_terms_days', $company->default_payment_terms_days) }}" placeholder="30" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                    <p class="text-xs text-slate-400 mt-1">{{ __('Used to suggest a due date on new invoices — e.g. 30 for Net 30. A client can override this on their own record.') }}</p>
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
                </div>
            </section>
            <section data-section="features" x-show="section === 'features'" x-cloak class="bg-white rounded-2xl border border-slate-100 shadow-sm">
                <header class="px-6 py-5 border-b border-slate-100">
                    <h3 class="text-base font-semibold text-slate-900">{{ __('Features & automation') }}</h3>
                    <p class="text-sm text-slate-500 mt-0.5">{{ __('Switch optional features on or off. Everything here is off by default and only changes behaviour once you enable it.') }}</p>
                </header>
                <div class="p-6 space-y-5">
<div class="grid sm:grid-cols-2 gap-5">
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <label class="block text-sm font-medium text-slate-700">{{ __('Inventory costing method') }}</label>
                    <select name="inventory_costing_method" class="rounded-lg border border-slate-200">
                        <option value="standard" @selected(old('inventory_costing_method', $company->inventory_costing_method) === 'standard')>{{ __('Standard cost (the item\'s purchase price — you update it)') }}</option>
                        <option value="weighted_average" @selected(old('inventory_costing_method', $company->inventory_costing_method) === 'weighted_average')>{{ __('Weighted average (updates automatically when a bill receives stock)') }}</option>
                        <option value="fifo" @selected(old('inventory_costing_method', $company->inventory_costing_method) === 'fifo')>{{ __('FIFO (first in, first out — oldest purchase cost is sold first)') }}</option>
                    </select>
                    <p class="text-xs text-slate-400">{{ __('With weighted average, each posted bill that receives stock blends its cost into the item\'s purchase price using the quantity already on hand, so cost of goods sold and stock value follow real purchase prices. It applies to bills posted from now on; it does not restate past sales.') }} {{ __('With FIFO, each invoice uses up the oldest purchase layers first and cost of goods sold is what those units actually cost. Stock without a purchase layer (opening stock, adjustments, returns, stock from before you switched) is costed at the item\'s purchase price, which FIFO keeps at the oldest layer on hand.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="inventory_ppv_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="inventory_ppv_enabled" value="1" class="rounded border-slate-300" @checked(old('inventory_ppv_enabled', $company->inventory_ppv_enabled))> {{ __('Record purchase price variances (standard cost only)') }}</label>
                    <p class="text-xs text-slate-400">{{ __('When a bill pays more or less for stock than the item\'s standard cost, the stock goes into Inventory at standard cost and the difference is posted to the Purchase Price Variance account, so the Inventory account keeps agreeing with the stock valuation. It applies only to bills posted from now on, only with the standard cost method, and items with no standard cost set are booked at what was paid.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="item_expense_accounts_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="item_expense_accounts_enabled" value="1" class="rounded border-slate-300" @checked(old('item_expense_accounts_enabled', $company->item_expense_accounts_enabled))> {{ __('Use a default expense account on items') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, an item can be given its own expense account (for example a subcontractor fee or transportation), and adding that item to a purchase bill pre-fills the line with it instead of the default Operating Expenses. You can still change the account on any line. Leave it off to choose the account on each bill line yourself.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <label class="block text-sm font-medium text-slate-700">{{ __('Documents dated in a filed VAT period') }}</label>
                    <select name="vat_filed_period_policy" class="rounded-lg border border-slate-200">
                        <option value="warn" @selected(old('vat_filed_period_policy', $company->vat_filed_period_policy ?? 'warn') === 'warn')>{{ __('Warn me, but allow it') }}</option>
                        <option value="block" @selected(old('vat_filed_period_policy', $company->vat_filed_period_policy ?? 'warn') === 'block')>{{ __('Block it') }}</option>
                        <option value="off" @selected(old('vat_filed_period_policy', $company->vat_filed_period_policy ?? 'warn') === 'off')>{{ __('Do nothing') }}</option>
                    </select>
                    <p class="text-xs text-slate-400">{{ __('Once a VAT return period is recorded as filed, an invoice, bill, expense or journal with VAT that is dated inside it would change a return you already submitted. Choose whether to be warned or to block it; any correction then belongs in the current period.') }}</p>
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
                @if (auth()->user()->isOwner())
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <label class="block text-sm font-medium text-slate-700">{{ __('Allowed sign-in IP addresses') }}</label>
                    <textarea name="ip_allowlist" rows="3" dir="ltr" placeholder="203.0.113.7&#10;10.1.0.0/16" class="w-full rounded-lg border border-slate-200 font-mono text-sm">{{ old('ip_allowlist', $company->ip_allowlist) }}</textarea>
                    <p class="text-xs text-slate-400">{{ __('One IP address or range per line. Leave empty to allow sign-in from anywhere. When set, every user of this company must sign in from a listed address, and sessions from other addresses are ended. Your own current address is :ip — it must be on the list.', ['ip' => request()->ip()]) }}</p>
                </div>
                @endif
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <label class="block text-sm font-medium text-slate-700">{{ __('Overselling control') }}</label>
                    <select name="stock_control" class="rounded-lg border border-slate-200">
                        <option value="off" @selected(old('stock_control', $company->stock_control ?? 'off') === 'off')>{{ __('Off — stock may go negative (default)') }}</option>
                        <option value="warn" @selected(old('stock_control', $company->stock_control) === 'warn')>{{ __('Warn — allow the sale but show which items are short') }}</option>
                        <option value="block" @selected(old('stock_control', $company->stock_control) === 'block')>{{ __('Block — refuse a sale that needs more than is available') }}</option>
                    </select>
                    <p class="text-xs text-slate-400">{{ __('Checked when an invoice is sent and at the POS. "Available" is the warehouse stock minus what confirmed sales orders have already promised to other customers.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <label class="block text-sm font-medium text-slate-700">{{ __('Expense claim allowances') }}</label>
                    <div class="flex flex-wrap items-center gap-2 text-sm text-slate-600">
                        {{ __('Mileage rate per km') }}
                        <input type="number" step="0.01" min="0" max="1000" name="mileage_rate" value="{{ old('mileage_rate', $company->mileage_rate) }}" class="w-28 rounded-lg border border-slate-200">
                        {{ __('Per-diem rate per day') }}
                        <input type="number" step="0.01" min="0" max="100000" name="per_diem_rate" value="{{ old('per_diem_rate', $company->per_diem_rate) }}" class="w-28 rounded-lg border border-slate-200">
                    </div>
                    <p class="text-xs text-slate-400">{{ __('Leave a rate empty to keep that kind of claim off. When set, staff can add "Mileage" (kilometres) and "Per diem" (days) lines to an expense claim; the amount is worked out from your rate, and it is booked without VAT because there is no VAT invoice.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="early_payment_discount_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="early_payment_discount_enabled" value="1" class="rounded border-slate-300" @checked(old('early_payment_discount_enabled', $company->early_payment_discount_enabled))> {{ __('Offer an early-payment discount on invoices (e.g. 2% if paid within 10 days)') }}</label>
                    <div class="flex flex-wrap items-center gap-2 text-sm text-slate-600">
                        {{ __('Default for new invoices:') }}
                        <input type="number" step="0.01" min="0" max="50" name="early_discount_percent" value="{{ old('early_discount_percent', $company->early_discount_percent) }}" class="w-24 rounded-lg border border-slate-200" placeholder="%">
                        % {{ __('if paid within') }}
                        <input type="number" min="1" max="365" name="early_discount_days" value="{{ old('early_discount_days', $company->early_discount_days) }}" class="w-24 rounded-lg border border-slate-200" placeholder="{{ __('days') }}">
                        {{ __('days') }}
                    </div>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, each invoice carries the offer, the terms are printed in its notes, and while the offer is open the invoice page offers a one-click credit note for the discount, because under Saudi VAT a discount given after the sale is documented with a credit note. The customer then pays the reduced amount.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="client_default_discount_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="client_default_discount_enabled" value="1" class="rounded border-slate-300" @checked(old('client_default_discount_enabled', $company->client_default_discount_enabled))> {{ __('Use a default discount per customer') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, each customer can carry a standing discount %, which fills the overall discount when you pick them on an invoice or quotation. You can still change it on the document.') }}</p>
                    <input type="hidden" name="max_discount_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="max_discount_enabled" value="1" class="rounded border-slate-300" @checked(old('max_discount_enabled', $company->max_discount_enabled))> {{ __('Limit the discount on invoices and quotations') }}</label>
                    <div class="flex items-center gap-2 ps-6">
                        <input type="number" step="0.01" min="0" max="100" name="max_discount_percent" value="{{ old('max_discount_percent', $company->max_discount_percent) }}" placeholder="10" class="w-24 rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <span class="text-sm text-slate-500">%</span>
                    </div>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, a document whose total discount (line discounts plus the overall discount) is above this percentage can only be saved by the owner or a user with the Approvals permission.') }}</p>
                    <input type="hidden" name="delivery_from_orders_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="delivery_from_orders_enabled" value="1" class="rounded border-slate-300" @checked(old('delivery_from_orders_enabled', $company->delivery_from_orders_enabled))> {{ __('Allow delivery notes straight from a sales order') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, a confirmed sales order gets a "Create delivery note" button so goods can ship before the invoice is raised. Delivered quantities are tracked against the order. Stock still moves when the invoice is issued.') }}</p>
                    <input type="hidden" name="customer_po_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="customer_po_enabled" value="1" class="rounded border-slate-300" @checked(old('customer_po_enabled', $company->customer_po_enabled))> {{ __('Use a customer PO number on invoices') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, invoices get a "Customer PO number" field and it is printed on the invoice. When off, the field and the printed line are hidden.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="price_lists_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="price_lists_enabled" value="1" class="rounded border-slate-300" @checked(old('price_lists_enabled', $company->price_lists_enabled))> {{ __('Use customer price lists (wholesale, VIP, ...)') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, an Items › Price Lists page appears, clients can be assigned a list, and invoices and quotations default to that list\'s price for the client. Leave it off to always use standard item prices.') }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-2">
                    <input type="hidden" name="supplier_portal_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="supplier_portal_enabled" value="1" class="rounded border-slate-300" @checked(old('supplier_portal_enabled', $company->supplier_portal_enabled))> {{ __('Enable the supplier portal') }}</label>
                    <p class="text-xs text-slate-400">{{ __('Off by default. When on, suppliers with an email on file can sign in with a one-time link at :url to see their posted bills, what is still unpaid and the payments made to them. They see only their own records.', ['url' => url('/supplier-portal/login')]) }}</p>
                </div>
                <div class="sm:col-span-2 rounded-lg border border-slate-100 p-4 space-y-3">
                    <input type="hidden" name="auto_statements_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="auto_statements_enabled" value="1" class="rounded border-slate-300" @checked(old('auto_statements_enabled', $company->auto_statements_enabled))> {{ __('Email monthly statements automatically to clients who owe money') }}</label>
                    <div class="mt-2 flex items-center gap-2 text-sm text-slate-600">{{ __('Send on day') }} <input type="number" min="1" max="28" name="auto_statements_day" value="{{ old('auto_statements_day', $company->auto_statements_day ?? 1) }}" class="w-20 rounded-lg border border-slate-200"> {{ __('of each month (clients need an email on file)') }}</div>
                    <input type="hidden" name="payment_receipt_email" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="payment_receipt_email" value="1" class="rounded border-slate-300" @checked(old('payment_receipt_email', $company->payment_receipt_email))> {{ __('Email clients a "payment received" confirmation when a payment is recorded on their invoice') }}</label>
                    <input type="hidden" name="branch_document_numbering" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="branch_document_numbering" value="1" class="rounded border-slate-300" @checked(old('branch_document_numbering', $company->branch_document_numbering))> {{ __('Separate invoice numbers per branch') }}</label>
                    <p class="-mt-1 text-xs text-slate-500">{{ __('Give each branch an invoice prefix (Branches) and its invoices count 1, 2, 3 on their own, for example INV-RUH-00001 and INV-JED-00001. Branches without a prefix keep the company-wide numbering.') }}</p>
                    <input type="hidden" name="require_void_reason" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="require_void_reason" value="1" class="rounded border-slate-300" @checked(old('require_void_reason', $company->require_void_reason))> {{ __('Require a reason when cancelling or voiding an invoice, bill, credit note or debit note') }}</label>
                    <p class="-mt-1 text-xs text-slate-500">{{ __('The reason is kept in the document\'s history. Bulk voiding is switched off while this is on, so every void gets its own reason.') }}</p>
                    <input type="hidden" name="restrict_cost_visibility" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="restrict_cost_visibility" value="1" class="rounded border-slate-300" @checked(old('restrict_cost_visibility', $company->restrict_cost_visibility))> {{ __('Hide purchase prices and margins from roles without the "View cost prices & margins" permission') }}</label>
                    <p class="-mt-1 text-xs text-slate-500">{{ __('Applies to the item purchase price, stock valuation, profitability and the stock-value columns. The owner and the Admin role always see them; give other roles the permission in Members & Roles.') }}</p>
                    <input type="hidden" name="warn_below_cost" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="warn_below_cost" value="1" class="rounded border-slate-300" @checked(old('warn_below_cost', $company->warn_below_cost))> {{ __('Warn when an invoice or quotation line is priced below the item\'s cost') }}</label>
                    <p class="-mt-1 text-xs text-slate-500">{{ __('A heads-up only — the document is still saved. It compares each line\'s price after discount with the item\'s purchase price.') }}</p>
                    <div class="rounded-lg border border-slate-100 p-3 space-y-2">
                        <p class="text-sm font-medium text-slate-700">{{ __('Password rules for your team') }}</p>
                        <div class="flex flex-wrap items-center gap-2 text-sm text-slate-600">{{ __('At least') }} <input type="number" min="8" max="64" name="password_min_length" value="{{ old('password_min_length', $company->password_min_length ?? 8) }}" class="w-20 rounded-lg border border-slate-200"> {{ __('characters') }}</div>
                        <input type="hidden" name="password_require_complexity" value="0">
                        <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="password_require_complexity" value="1" class="rounded border-slate-300" @checked(old('password_require_complexity', $company->password_require_complexity))> {{ __('Require upper and lower case letters, a number and a symbol') }}</label>
                        <div class="flex flex-wrap items-center gap-2 text-sm text-slate-600">{{ __('Ask for a new password every') }} <input type="number" min="30" max="730" name="password_expiry_days" value="{{ old('password_expiry_days', $company->password_expiry_days) }}" placeholder="—" class="w-24 rounded-lg border border-slate-200"> {{ __('days (leave empty for never)') }}</div>
                        <p class="text-xs text-slate-500">{{ __('Applies when someone sets or changes a password from now on. Existing passwords stay valid until they expire or are changed.') }}</p>
                    </div>
                    @if (auth()->user()->isOwner())
                    <div class="rounded-lg border border-slate-100 p-3 space-y-2">
                        <p class="text-sm font-medium text-slate-700">{{ __('Sign-in protection') }}</p>
                        <div class="flex flex-wrap items-center gap-2 text-sm text-slate-600">
                            {{ __('Require two-factor authentication for') }}
                            <select name="require_two_factor" class="rounded-lg border border-slate-200 text-sm">
                                <option value="" @selected(! old('require_two_factor', $company->require_two_factor))>{{ __('Nobody') }}</option>
                                <option value="owner" @selected(old('require_two_factor', $company->require_two_factor) === 'owner')>{{ __('The owner only') }}</option>
                                <option value="all" @selected(old('require_two_factor', $company->require_two_factor) === 'all')>{{ __('Everyone') }}</option>
                            </select>
                            {{ __('after a grace period of') }}
                            <input type="number" min="0" max="60" name="two_factor_grace_days" value="{{ old('two_factor_grace_days', 7) }}" class="w-16 rounded-lg border border-slate-200"> {{ __('days') }}
                        </div>
                        @if ($company->require_two_factor && $company->two_factor_enforce_from)
                            <p class="text-xs text-slate-500">{{ $company->two_factor_enforce_from->isFuture() ? __('Enforced from :date.', ['date' => $company->two_factor_enforce_from->format('Y-m-d')]) : __('Enforced now.') }}</p>
                        @endif
                        <div class="flex flex-wrap items-center gap-2 text-sm text-slate-600">{{ __('Sign users out after') }} <input type="number" min="5" max="720" name="idle_timeout_minutes" value="{{ old('idle_timeout_minutes', $company->idle_timeout_minutes) }}" placeholder="—" class="w-24 rounded-lg border border-slate-200"> {{ __('idle minutes (leave empty for never)') }}</div>
                        <p class="text-xs text-slate-500">{{ __('Two-factor uses an authenticator app. Anyone it applies to who has none is taken to the setup page once the grace period ends.') }}</p>
                    </div>
                    @endif
                    <input type="hidden" name="mark_reprints_as_copy" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="mark_reprints_as_copy" value="1" class="rounded border-slate-300" @checked(old('mark_reprints_as_copy', $company->mark_reprints_as_copy))> {{ __('Stamp COPY on invoice PDFs downloaded after the first time') }}</label>
                    <p class="-mt-1 text-xs text-slate-500">{{ __('The first download from the app is the original. Emailed invoices and the customer\'s own pay link are not stamped.') }}</p>
                    <input type="hidden" name="new_device_alert" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="new_device_alert" value="1" class="rounded border-slate-300" @checked(old('new_device_alert', $company->new_device_alert))> {{ __('Email a user when their account signs in from a new device or browser') }}</label>
                    <input type="hidden" name="duplicate_bill_guard" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="duplicate_bill_guard" value="1" class="rounded border-slate-300" @checked(old('duplicate_bill_guard', $company->duplicate_bill_guard))> {{ __('Warn before saving a bill whose supplier reference was already used for that supplier') }}</label>
                    <input type="hidden" name="due_reminder_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="due_reminder_enabled" value="1" class="rounded border-slate-300" @checked(old('due_reminder_enabled', $company->due_reminder_enabled))> {{ __('Email clients a friendly reminder before an invoice falls due') }}</label>
                    <div class="mt-2 flex items-center gap-2 text-sm text-slate-600">{{ __('Send') }} <input type="number" min="1" max="30" name="due_reminder_days" value="{{ old('due_reminder_days', $company->due_reminder_days ?? 3) }}" class="w-20 rounded-lg border border-slate-200"> {{ __('day(s) before the due date (clients need an email on file; one reminder per invoice)') }}</div>
                    <input type="hidden" name="quotation_expiry_reminder_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="quotation_expiry_reminder_enabled" value="1" class="rounded border-slate-300" @checked(old('quotation_expiry_reminder_enabled', $company->quotation_expiry_reminder_enabled))> {{ __('Remind the quotation creator before an issued quotation expires') }}</label>
                    <div class="mt-2 flex items-center gap-2 text-sm text-slate-600">{{ __('Remind') }} <input type="number" min="1" max="30" name="quotation_expiry_reminder_days" value="{{ old('quotation_expiry_reminder_days', $company->quotation_expiry_reminder_days ?? 3) }}" class="w-20 rounded-lg border border-slate-200"> {{ __('day(s) before the expiry date (one reminder per quotation)') }}</div>
                    <input type="hidden" name="quotation_expiry_reminder_email_client" value="0">
                    <label class="flex items-center gap-2 text-sm font-medium text-slate-700"><input type="checkbox" name="quotation_expiry_reminder_email_client" value="1" class="rounded border-slate-300" @checked(old('quotation_expiry_reminder_email_client', $company->quotation_expiry_reminder_email_client))> {{ __('Also email the client (needs an email on file)') }}</label>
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
</div>
                </div>
            </section>
            <section data-section="regional" x-show="section === 'regional'" x-cloak class="bg-white rounded-2xl border border-slate-100 shadow-sm">
                <header class="px-6 py-5 border-b border-slate-100">
                    <h3 class="text-base font-semibold text-slate-900">{{ __('Formatting & regional') }}</h3>
                    <p class="text-sm text-slate-500 mt-0.5">{{ __('How numbers, dates, fiscal year and VAT filing work for your company.') }}</p>
                </header>
                <div class="p-6 space-y-5">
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
            @php
                $__tzChoices = ['Asia/Riyadh', 'Asia/Dubai', 'Asia/Kuwait', 'Asia/Qatar', 'Asia/Bahrain', 'Asia/Muscat', 'Asia/Amman', 'Africa/Cairo', 'Europe/Istanbul', 'Europe/London', 'UTC'];
                $__tzCurrent = (string) old('timezone', $company->timezone);
                if ($__tzCurrent !== '' && ! in_array($__tzCurrent, $__tzChoices, true)) {
                    $__tzChoices[] = $__tzCurrent;
                }
                $__tzEffective = $company->timezone ?: \App\Models\Setting::get('general_default_timezone', config('app.timezone'));
            @endphp
            @if (in_array($__tzEffective, ['UTC', 'GMT', 'Etc/UTC'], true))
                <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                    {{ __('Your company is on UTC. Invoices, bills and ZATCA documents are dated in the company timezone, so one created late in the evening in Saudi Arabia would carry the previous day. Choose Asia/Riyadh (UTC+3).') }}
                </div>
            @endif
            <div class="grid sm:grid-cols-4 gap-4">
                <div>
                    <label class="block text-sm font-medium text-slate-700">{{ __('Timezone') }}</label>
                    <select name="timezone" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('Platform default') }}</option>
                        @foreach ($__tzChoices as $__tz)
                            <option value="{{ $__tz }}" @selected($__tzCurrent === $__tz)>{{ $__tz }} (UTC{{ \Illuminate\Support\Carbon::now($__tz)->format('P') }})</option>
                        @endforeach
                    </select>
                </div>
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

                </div>
            </section>
            <div x-show="['profile','address','sales','features','regional'].includes(section)" class="sticky bottom-0 z-10 -mx-1 rounded-xl border border-slate-200 bg-white/90 px-5 py-3 backdrop-blur flex items-center justify-between gap-3 shadow-sm">
                <p class="text-xs text-slate-500">{{ __('Changes in all company sections are saved together.') }}</p>
                <button type="submit" class="rounded-lg bg-brand-600 px-6 py-2.5 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save settings') }}</button>
            </div>
        </form>

            <div data-section="branches" x-show="section === 'branches'" x-cloak>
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
            </div>

    {{-- ============ Documents ============ --}}
    <div x-show="section === 'documents'" x-cloak>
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
    <div x-show="section === 'security'" x-cloak class="space-y-6">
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
    <div x-show="section === 'integrations'" x-cloak class="grid sm:grid-cols-2 gap-4">
        @foreach ([
            ['title' => __('API tokens'), 'desc' => __('Generate personal access tokens to use the Daftari API from your own scripts and integrations.'), 'route' => 'app.settings.api-tokens'],
            ['title' => __('Import invoices, bills & payments'), 'desc' => __('Move open documents over from another system, with a preview before anything is saved.'), 'route' => 'app.document-import.show'],
            ['title' => __('Approval delegation'), 'desc' => __('Going on leave? Let a colleague approve in your place for a set period.'), 'route' => 'app.approval-delegations.index'],
            ['title' => __('Tags'), 'desc' => __('Manage the labels you put on clients, suppliers, items, invoices and bills.'), 'route' => 'app.tags.index'],
            ['title' => __('API documentation'), 'desc' => __('Every endpoint, its fields, authentication, rate limits and webhook signing — with copy-ready examples.'), 'route' => 'app.settings.api-docs'],
            ['title' => __('Data & privacy'), 'desc' => __('Export all company data, and answer a person\'s request to see or erase their personal data (PDPL).'), 'route' => 'app.settings.privacy'],
            ['title' => __('Email history'), 'desc' => __('See which emails your company sent — invoices, statements, reminders — and to whom.'), 'route' => 'app.settings.email-history'],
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
    <div x-show="section === 'rules'" x-cloak class="grid sm:grid-cols-2 gap-4">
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
