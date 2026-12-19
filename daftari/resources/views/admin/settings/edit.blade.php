@extends('layouts.admin')

@section('title', __('Platform settings'))

@section('content')
<div x-data="{
    tab: 'general',
    valid: ['general','identity','branding','signup','maintenance','features','mail','storage','integrations','system'],
    init() {
        const saved = (location.hash || '').slice(1) || sessionStorage.getItem('admin.settings.tab');
        if (saved && this.valid.includes(saved)) this.tab = saved;
    },
    go(key) {
        this.tab = key;
        sessionStorage.setItem('admin.settings.tab', key);
        history.replaceState(null, '', '#' + key);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    },
}" class="max-w-6xl">

    <div class="mb-6">
        <h2 class="text-xl font-bold text-slate-900">{{ __('Platform settings') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Defaults, identity, sign-up, email, storage and system tools for the whole platform.') }}</p>
    </div>

    <div class="flex flex-col lg:flex-row gap-8">
    <nav class="lg:w-60 lg:shrink-0" aria-label="{{ __('Settings sections') }}">
        <div class="lg:sticky lg:top-4 flex lg:flex-col gap-1 overflow-x-auto lg:overflow-visible pb-2 lg:pb-0">
            <div class="hidden lg:block px-3 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400 first:pt-0">{{ __('Platform') }}</div>
            <button type="button" @click="go('general')" :class="tab === 'general' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M10.343 3.94c.09-.542.56-.94 1.11-.94h1.093c.55 0 1.02.398 1.11.94l.149.894c.07.424.384.764.78.93.398.164.855.142 1.205-.108l.737-.527a1.125 1.125 0 011.45.12l.773.774c.39.389.44 1.002.12 1.45l-.527.737c-.25.35-.272.806-.107 1.204.165.397.505.71.93.78l.893.15c.543.09.94.56.94 1.109v1.094c0 .55-.397 1.02-.94 1.11l-.893.149c-.425.07-.765.383-.93.78-.165.398-.143.854.107 1.204l.527.738c.32.447.269 1.06-.12 1.45l-.774.773a1.125 1.125 0 01-1.449.12l-.738-.527c-.35-.25-.806-.272-1.203-.107-.397.165-.71.505-.781.929l-.149.894c-.09.542-.56.94-1.11.94h-1.094c-.55 0-1.019-.398-1.11-.94l-.148-.894c-.071-.424-.384-.764-.781-.93-.398-.164-.854-.142-1.204.108l-.738.527c-.447.32-1.06.269-1.45-.12l-.773-.774a1.125 1.125 0 01-.12-1.45l.527-.737c.25-.35.273-.806.108-1.204-.165-.397-.505-.71-.93-.78l-.894-.15c-.542-.09-.94-.56-.94-1.109v-1.094c0-.55.398-1.02.94-1.11l.894-.149c.424-.07.765-.383.93-.78.165-.398.143-.854-.107-1.204l-.527-.738a1.125 1.125 0 01.12-1.45l.773-.773a1.125 1.125 0 011.45-.12l.737.527c.35.25.807.272 1.204.107.397-.165.71-.505.78-.929l.15-.894z M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                <span>{{ __('General') }}</span>
            </button>
            <button type="button" @click="go('identity')" :class="tab === 'identity' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 9h3.75M15 12h3.75M15 15h3.75M4.5 19.5h15a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25v10.5A2.25 2.25 0 004.5 19.5zm6-10.125a1.875 1.875 0 11-3.75 0 1.875 1.875 0 013.75 0zm1.294 6.336a6.721 6.721 0 01-3.17.789 6.721 6.721 0 01-3.168-.789 3.376 3.376 0 016.338 0z"/></svg>
                <span>{{ __('Platform Identity') }}</span>
            </button>
            <button type="button" @click="go('branding')" :class="tab === 'branding' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9.53 16.122a3 3 0 00-5.78 1.128 2.25 2.25 0 01-2.4 2.245 4.5 4.5 0 008.4-2.245c0-.399-.078-.78-.22-1.128zm0 0a15.998 15.998 0 003.388-1.62m-5.043-.025a15.994 15.994 0 011.622-3.395m3.42 3.42a15.995 15.995 0 004.764-4.648l3.876-5.814a1.151 1.151 0 00-1.597-1.597L14.146 6.32a15.996 15.996 0 00-4.649 4.763m3.42 3.42a6.776 6.776 0 00-3.42-3.42"/></svg>
                <span>{{ __('Branding') }}</span>
            </button>
            <button type="button" @click="go('signup')" :class="tab === 'signup' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M18 7.5v3m0 0v3m0-3h3m-3 0h-3m-2.25-4.125a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zM3 19.235v-.11a6.375 6.375 0 0112.75 0v.109A12.318 12.318 0 019.374 21c-2.331 0-4.512-.645-6.374-1.766z"/></svg>
                <span>{{ __('Signup') }}</span>
            </button>
            <button type="button" @click="go('features')" :class="tab === 'features' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z"/></svg>
                <span>{{ __('Features') }}</span>
            </button>
            <div class="hidden lg:block px-3 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400 first:pt-0">{{ __('Operations') }}</div>
            <button type="button" @click="go('maintenance')" :class="tab === 'maintenance' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M11.42 15.17L17.25 21A2.652 2.652 0 0021 17.25l-5.877-5.877M11.42 15.17l2.496-3.03c.317-.384.74-.626 1.208-.766M11.42 15.17l-4.655 5.653a2.548 2.548 0 11-3.586-3.586l6.837-5.63m5.108-.233c.55-.164 1.163-.188 1.743-.14a4.5 4.5 0 004.486-6.336l-3.276 3.277a3.004 3.004 0 01-2.25-2.25l3.276-3.276a4.5 4.5 0 00-6.336 4.486c.091 1.076-.071 2.264-.904 2.95l-.102.085m-1.745 1.437L5.909 7.5H4.5L2.25 3.75l1.5-1.5L7.5 4.5v1.409l4.26 4.26m-1.745 1.437l1.745-1.437m6.615 8.206L15.75 15.75M4.867 19.125h.008v.008h-.008v-.008z"/></svg>
                <span>{{ __('Maintenance') }}</span>
            </button>
            <button type="button" @click="go('system')" :class="tab === 'system' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5.25 14.25h13.5m-13.5 0a3 3 0 01-3-3m3 3a3 3 0 100 6h13.5a3 3 0 100-6m-16.5-3a3 3 0 013-3h13.5a3 3 0 013 3m-19.5 0a4.5 4.5 0 01.9-2.7L5.737 5.1a3.375 3.375 0 012.7-1.35h7.126c1.062 0 2.062.5 2.7 1.35l2.587 3.45a4.5 4.5 0 01.9 2.7m0 0a3 3 0 01-3 3m0 3h.008v.008h-.008v-.008zm0-6h.008v.008h-.008v-.008zm-3 6h.008v.008h-.008v-.008zm0-6h.008v.008h-.008v-.008z"/></svg>
                <span>{{ __('System') }}</span>
            </button>
            <div class="hidden lg:block px-3 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400 first:pt-0">{{ __('Delivery') }}</div>
            <button type="button" @click="go('mail')" :class="tab === 'mail' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75"/></svg>
                <span>{{ __('Email') }}</span>
            </button>
            <button type="button" @click="go('storage')" :class="tab === 'storage' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M20.25 6.375c0 2.278-3.694 4.125-8.25 4.125S3.75 8.653 3.75 6.375m16.5 0c0-2.278-3.694-4.125-8.25-4.125S3.75 4.097 3.75 6.375m16.5 0v11.25c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125V6.375m16.5 0v3.75m-16.5-3.75v3.75m16.5 0v3.75C20.25 16.153 16.556 18 12 18s-8.25-1.847-8.25-4.125v-3.75m16.5 0c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125"/></svg>
                <span>{{ __('Storage') }}</span>
            </button>
            <button type="button" @click="go('integrations')" :class="tab === 'integrations' ? 'bg-brand-50 text-brand-700 font-semibold' : 'text-slate-600 hover:bg-slate-100'" class="flex items-center gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm transition-colors text-start">
                <svg class="h-[18px] w-[18px] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="1.6" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M13.19 8.688a4.5 4.5 0 011.242 7.244l-4.5 4.5a4.5 4.5 0 01-6.364-6.364l1.757-1.757m13.35-.622l1.757-1.757a4.5 4.5 0 00-6.364-6.364l-4.5 4.5a4.5 4.5 0 001.242 7.244"/></svg>
                <span>{{ __('Integrations') }}</span>
            </button>
            <div class="hidden lg:block px-3 pt-4 pb-1 text-[11px] font-semibold uppercase tracking-wider text-slate-400">{{ __('Related') }}</div>
            <a href="{{ route('admin.settings.payment-gateways') }}" class="flex items-center justify-between gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm text-slate-600 hover:bg-slate-100">{{ __('Payment gateways') }} <span class="text-slate-300">&rsaquo;</span></a>
            <a href="{{ route('admin.certificates.index') }}" class="flex items-center justify-between gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm text-slate-600 hover:bg-slate-100">{{ __('Certificates & compliance documents') }} <span class="text-slate-300">&rsaquo;</span></a>
            <a href="{{ route('admin.currencies.index') }}" class="flex items-center justify-between gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm text-slate-600 hover:bg-slate-100">{{ __('Currencies') }} <span class="text-slate-300">&rsaquo;</span></a>
            <a href="{{ route('admin.backups.index') }}" class="flex items-center justify-between gap-3 whitespace-nowrap rounded-lg px-3 py-2 text-sm text-slate-600 hover:bg-slate-100">{{ __('Backups') }} <span class="text-slate-300">&rsaquo;</span></a>
        </div>
    </nav>

        <div class="min-w-0 flex-1 space-y-6">

    {{-- ============ General ============ --}}
    <div x-show="tab === 'general'" x-cloak>
        <form method="POST" action="{{ route('admin.settings.general.update') }}" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-4">
            @csrf
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('General') }}</h3>
                <p class="text-sm text-slate-500">{{ __('Platform-wide defaults applied to new companies and to every visitor before they choose otherwise.') }}</p>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Platform name') }}</label>
                    <input type="text" name="general_platform_name" required maxlength="255" value="{{ old('general_platform_name', $settings['general_platform_name']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Platform URL') }}</label>
                    <input type="url" name="general_platform_url" required maxlength="255" value="{{ old('general_platform_url', $settings['general_platform_url']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Default country') }}</label>
                    <select name="general_default_country" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        @foreach ($countries as $code => $label)
                            <option value="{{ $code }}" @selected(old('general_default_country', $settings['general_default_country']) === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Default timezone') }}</label>
                    <select name="general_default_timezone" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        @foreach ($timezones as $tz)
                            <option value="{{ $tz }}" @selected(old('general_default_timezone', $settings['general_default_timezone']) === $tz)>{{ $tz }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-slate-400 mt-1">{{ __('Stored platform-wide; companies do not yet have their own timezone field.') }}</p>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Default language') }}</label>
                    <select name="general_default_language" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        @foreach ($languages as $code => $label)
                            <option value="{{ $code }}" @selected(old('general_default_language', $settings['general_default_language']) === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Default currency') }}</label>
                    <select name="general_default_currency" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        @foreach ($currencies as $currency)
                            <option value="{{ $currency->code }}" @selected(old('general_default_currency', $settings['general_default_currency']) === $currency->code)>{{ $currency->code }} — {{ $currency->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Date format') }}</label>
                    <select name="general_date_format" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        @foreach ($dateFormats as $format)
                            <option value="{{ $format }}" @selected(old('general_date_format', $settings['general_date_format']) === $format)>{{ \Illuminate\Support\Carbon::now()->format($format) }} ({{ $format }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Time format') }}</label>
                    <select name="general_time_format" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <option value="24h" @selected(old('general_time_format', $settings['general_time_format']) === '24h')>{{ __('24-hour') }} (14:30)</option>
                        <option value="12h" @selected(old('general_time_format', $settings['general_time_format']) === '12h')>{{ __('12-hour') }} (2:30 PM)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Fiscal year start') }}</label>
                    <select name="general_fiscal_year_start" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        @foreach ([1=>__('January'),2=>__('February'),3=>__('March'),4=>__('April'),5=>__('May'),6=>__('June'),7=>__('July'),8=>__('August'),9=>__('September'),10=>__('October'),11=>__('November'),12=>__('December')] as $num => $label)
                            <option value="{{ $num }}" @selected((int) old('general_fiscal_year_start', $settings['general_fiscal_year_start']) === $num)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="space-y-2 pt-2 border-t border-slate-100">
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="general_allow_registrations" value="1" @checked(old('general_allow_registrations', $settings['general_allow_registrations'])) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                    {{ __('Allow new company registrations') }}
                </label>
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="general_allow_demo_accounts" value="1" @checked(old('general_allow_demo_accounts', $settings['general_allow_demo_accounts'])) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                    {{ __('Allow demo accounts') }}
                </label>
            </div>

            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save General settings') }}</button>
        </form>
    </div>

    {{-- ============ Platform Identity ============ --}}
    <div x-show="tab === 'identity'" x-cloak>
        <form method="POST" action="{{ route('admin.settings.identity.update') }}" enctype="multipart/form-data" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-4">
            @csrf
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('Platform Identity') }}</h3>
                <p class="text-sm text-slate-500">{{ __('Your legal/registered identity — shown on SaaS subscription receipts and the marketing site footer. Leave VAT/CR/address blank until you have your real registered numbers.') }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-6">
                <div class="flex items-center gap-4">
                    @if ($branding['logo_path'])
                        <img src="{{ Storage::url($branding['logo_path']) }}" alt="" class="h-14 w-14 rounded-lg object-cover border border-slate-200">
                    @else
                        <div class="h-14 w-14 rounded-lg border border-dashed border-slate-200 flex items-center justify-center text-slate-300 text-xs text-center">{{ __('Logo') }}</div>
                    @endif
                    <div>
                        <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Logo') }}</label>
                        <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-slate-600 hover:file:bg-slate-200">
                    </div>
                </div>
                <div class="flex items-center gap-4">
                    @if ($branding['favicon_path'])
                        <img src="{{ Storage::url($branding['favicon_path']) }}" alt="" class="h-14 w-14 rounded-lg object-cover border border-slate-200 bg-slate-50 p-2">
                    @else
                        <div class="h-14 w-14 rounded-lg border border-dashed border-slate-200 flex items-center justify-center text-slate-300 text-xs text-center">{{ __('Favicon') }}</div>
                    @endif
                    <div>
                        <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Favicon') }}</label>
                        <input type="file" name="favicon" accept="image/png,image/x-icon,image/webp" class="text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-slate-600 hover:file:bg-slate-200">
                    </div>
                </div>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Company name') }}</label>
                    <input type="text" name="platform_name" required maxlength="255" value="{{ old('platform_name', $settings['platform_name']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Company name (Arabic)') }}</label>
                    <input type="text" name="platform_name_ar" maxlength="255" value="{{ old('platform_name_ar', $settings['platform_name_ar']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('VAT number') }}</label>
                    <input type="text" name="platform_vat_number" maxlength="20" value="{{ old('platform_vat_number', $settings['platform_vat_number']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('CR number') }}</label>
                    <input type="text" name="platform_cr_number" maxlength="20" value="{{ old('platform_cr_number', $settings['platform_cr_number']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Phone') }}</label>
                    <input type="text" name="platform_phone" maxlength="30" value="{{ old('platform_phone', $settings['platform_phone']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Email') }}</label>
                    <input type="email" name="platform_email" maxlength="255" value="{{ old('platform_email', $settings['platform_email']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Website') }}</label>
                    <input type="url" name="platform_website" maxlength="255" value="{{ old('platform_website', $settings['platform_website']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('National address') }}</label>
                    <input type="text" name="platform_address" maxlength="255" value="{{ old('platform_address', $settings['platform_address']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>

            <div class="pt-4 border-t border-slate-100">
                <div class="flex items-center gap-2">
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Bill subscriptions through this company') }}</label>
                    <span class="rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold uppercase text-amber-700">{{ __('One-time setup') }}</span>
                </div>
                <select name="platform_billing_company_id" class="mt-1 w-full max-w-md rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <option value="">{{ __('Not set — send a plain payment receipt') }}</option>
                    @foreach ($billingCompanies as $billingCompany)
                        <option value="{{ $billingCompany->id }}" @selected((string) old('platform_billing_company_id', $settings['platform_billing_company_id']) === (string) $billingCompany->id)>{{ $billingCompany->name }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-slate-400">{{ __('Set this once. From then on every subscription payment — from any customer, forever — automatically becomes a real ZATCA-compliant tax invoice issued from the company you pick here, with no further action from you. You never need to choose a company again per payment. Leave unset to keep sending a plain payment receipt with no tax-invoice fields.') }}</p>

                @if ($currentBillingCompany)
                    <div class="mt-3 rounded-lg border border-slate-100 bg-slate-50 p-3 text-xs">
                        <p class="font-semibold text-slate-700">{{ __('Currently billing subscriptions through') }}: {{ $currentBillingCompany->name }}</p>
                        @if ($currentBillingCompany->isZatcaOnboarded())
                            <p class="mt-1 text-emerald-700">{{ __('ZATCA Phase 2 is already onboarded for this company — subscription invoices join the same sync queue as its other invoices, no separate setup needed.') }}</p>
                            <p class="mt-1 text-slate-500">
                                {{ __('Sync mode') }}: <span class="font-semibold text-slate-700">{{ $currentBillingCompany->zatca_sync_frequency === 'manual' ? __('Manual only') : ucfirst($currentBillingCompany->zatca_sync_frequency) }}</span>
                                @if ($currentBillingCompany->zatca_sync_frequency === 'manual')
                                    — {{ __('nothing syncs on its own; use "Sync now" below (or the same button in Admin → ZATCA) whenever you want to push pending invoices to ZATCA.') }}
                                @else
                                    — {{ __('pending invoices sync automatically on this cadence; "Sync now" below pushes them immediately instead of waiting.') }}
                                @endif
                            </p>
                            @if ($currentBillingCompanyPendingSyncCount !== null)
                                <div class="mt-2 flex items-center gap-2">
                                    <span class="rounded-full bg-amber-50 px-2 py-0.5 font-semibold text-amber-700">{{ __(':count pending', ['count' => $currentBillingCompanyPendingSyncCount]) }}</span>
                                    @if ($currentBillingCompanyPendingSyncCount > 0)
                                        {{-- A <form> can't nest inside this section's own outer <form> (browsers
                                             silently close the outer one early, stranding "Save Identity settings"
                                             below outside any form) — so this button submits a detached form
                                             declared after the outer form closes, referenced via the HTML5
                                             form="" attribute. --}}
                                        <button type="submit" form="sync-billing-company-{{ $currentBillingCompany->id }}" class="rounded-full bg-brand-600 px-2.5 py-0.5 font-semibold text-white hover:bg-brand-700">{{ __('Sync now') }}</button>
                                        <a href="{{ route('admin.zatca.companies.pending', $currentBillingCompany) }}" class="font-semibold text-brand-700 hover:underline">{{ __('or sync one at a time') }}</a>
                                    @endif
                                </div>
                            @endif
                        @else
                            <p class="mt-1 text-slate-500">{{ __('This company is not yet ZATCA Phase 2 onboarded, so subscription invoices currently get a Phase 1 QR code only. Complete onboarding for this company (once) to get Phase 2 XML for subscription invoices too — the same sync will then cover them alongside its other invoices automatically.') }}</p>
                        @endif
                        <div class="mt-2 flex flex-wrap gap-3">
                            <a href="{{ route('admin.zatca.index', ['q' => $currentBillingCompany->name]) }}" class="font-semibold text-brand-700 hover:underline">{{ __('View ZATCA status for this company') }}</a>
                            <a href="{{ route('admin.reports.vat', ['company_id' => $currentBillingCompany->id]) }}" class="font-semibold text-brand-700 hover:underline">{{ __('View this company\'s VAT report') }}</a>
                        </div>
                    </div>
                @endif

                <label class="mt-4 block text-xs font-semibold uppercase text-slate-500">{{ __('Subscription invoice number prefix') }}</label>
                <input type="text" name="platform_billing_invoice_prefix" maxlength="10" placeholder="SUB" value="{{ old('platform_billing_invoice_prefix', $settings['platform_billing_invoice_prefix']) }}" class="mt-1 w-full max-w-[160px] rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                <p class="mt-1 text-xs text-slate-400">{{ __('Subscription invoices get their own separate number sequence (e.g. SUB-00001) so they never share or skip numbers with that company\'s own regular invoices — useful if your billing company also runs a real business of its own through this account.') }}</p>
            </div>

            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save Identity settings') }}</button>
        </form>

        @if ($currentBillingCompany && $currentBillingCompanyPendingSyncCount > 0)
            <form id="sync-billing-company-{{ $currentBillingCompany->id }}" method="POST" action="{{ route('admin.zatca.companies.sync', $currentBillingCompany) }}" data-confirm="{{ __('Sync all pending document(s) for :name now?', ['name' => $currentBillingCompany->name]) }}">
                @csrf
            </form>
        @endif
    </div>

    {{-- ============ Branding ============ --}}
    <div x-show="tab === 'branding'" x-cloak>
        <form method="POST" action="{{ route('admin.settings.branding') }}" enctype="multipart/form-data" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-4">
            @csrf
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('Branding') }}</h3>
                <p class="text-sm text-slate-500">{{ __('Colors and logo variants used across the app, login screen, PDFs, and emails. Leave a color blank to keep the default Daftari palette.') }}</p>
            </div>

            <div class="grid sm:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Primary color') }}</label>
                    <div class="mt-1 flex items-center gap-2">
                        <input type="color" value="{{ old('branding_primary_color', $branding['primary_color'] ?: '#0f9068') }}" oninput="this.nextElementSibling.value = this.value" class="h-9 w-9 rounded border border-slate-200 p-0.5">
                        <input type="text" name="branding_primary_color" value="{{ old('branding_primary_color', $branding['primary_color']) }}" placeholder="#0f9068" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Secondary color') }}</label>
                    <div class="mt-1 flex items-center gap-2">
                        <input type="color" value="{{ old('branding_secondary_color', $branding['secondary_color'] ?: '#3fcd97') }}" oninput="this.nextElementSibling.value = this.value" class="h-9 w-9 rounded border border-slate-200 p-0.5">
                        <input type="text" name="branding_secondary_color" value="{{ old('branding_secondary_color', $branding['secondary_color']) }}" placeholder="#3fcd97" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Sidebar color') }}</label>
                    <div class="mt-1 flex items-center gap-2">
                        <input type="color" value="{{ old('branding_sidebar_color', $branding['sidebar_color'] ?: '#020617') }}" oninput="this.nextElementSibling.value = this.value" class="h-9 w-9 rounded border border-slate-200 p-0.5">
                        <input type="text" name="branding_sidebar_color" value="{{ old('branding_sidebar_color', $branding['sidebar_color']) }}" placeholder="#020617" class="w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                </div>
            </div>

            <div class="grid sm:grid-cols-2 gap-4 pt-2 border-t border-slate-100">
                @foreach ([
                    'login_logo' => ['label' => __('Login page logo'), 'path' => $branding['login_logo_path']],
                    'pdf_logo' => ['label' => __('PDF logo'), 'path' => $branding['pdf_logo_path']],
                    'email_logo' => ['label' => __('Email logo'), 'path' => $branding['email_logo_path']],
                    'favicon' => ['label' => __('Favicon'), 'path' => $branding['favicon_path']],
                ] as $field => $meta)
                    <div class="flex items-center gap-4">
                        @if ($meta['path'])
                            <img src="{{ Storage::url($meta['path']) }}" alt="" class="h-12 w-12 rounded-lg object-cover border border-slate-200 bg-slate-50 p-1">
                        @else
                            <div class="h-12 w-12 rounded-lg border border-dashed border-slate-200 flex items-center justify-center text-slate-300 text-[10px] text-center">{{ __('None') }}</div>
                        @endif
                        <div>
                            <label class="block text-xs font-medium text-slate-500 mb-1">{{ $meta['label'] }}</label>
                            <input type="file" name="{{ $field }}" accept="image/png,image/jpeg,image/webp,image/x-icon" class="text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-slate-600 hover:file:bg-slate-200">
                        </div>
                    </div>
                @endforeach
            </div>
            <p class="text-xs text-slate-400">{{ __('Favicon here is the same setting as on the Platform Identity tab — uploading it in either place updates both.') }}</p>

            <div class="pt-2 border-t border-slate-100">
                <div class="flex items-center gap-4">
                    @if ($branding['social_image_path'])
                        <img src="{{ Storage::url($branding['social_image_path']) }}" alt="" class="h-12 w-20 rounded-lg object-cover border border-slate-200 bg-slate-50 p-1">
                    @else
                        <div class="h-12 w-20 rounded-lg border border-dashed border-slate-200 flex items-center justify-center text-slate-300 text-[10px] text-center">{{ __('None') }}</div>
                    @endif
                    <div>
                        <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Social share image') }}</label>
                        <input type="file" name="social_image" accept="image/png,image/jpeg,image/webp" class="text-sm text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-slate-600 hover:file:bg-slate-200">
                    </div>
                </div>
                <p class="text-xs text-slate-400 mt-2">{{ __('Shown as the preview image when the marketing site is shared on WhatsApp, LinkedIn, X, or Slack. Recommended size 1200×630px. Falls back to the platform logo if not set.') }}</p>
            </div>

            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save Branding') }}</button>
        </form>
    </div>

    {{-- ============ Signup ============ --}}
    <div x-show="tab === 'signup'" x-cloak>
        <form method="POST" action="{{ route('admin.settings.signup.update') }}" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-4">
            @csrf
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('Signup') }}</h3>
                <p class="text-sm text-slate-500">{{ __('Applies to every new company that registers from here on — existing trials keep their original end date.') }}</p>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Trial days') }}</label>
                    <input type="number" name="trial_days" min="1" max="365" required value="{{ old('trial_days', $settings['trial_days']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Default plan') }}</label>
                    <select name="signup_default_plan_id" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <option value="">{{ __('None (first active plan)') }}</option>
                        @foreach ($plans as $plan)
                            <option value="{{ $plan->id }}" @selected((string) old('signup_default_plan_id', $settings['signup_default_plan_id']) === (string) $plan->id)>{{ $plan->name }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-slate-400 mt-1">{{ __('Pre-selected on the registration form — the customer can still change it.') }}</p>
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Support email shown to customers') }}</label>
                    <input type="email" name="support_email" required value="{{ old('support_email', $settings['support_email']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>

            <div class="space-y-2 pt-2 border-t border-slate-100">
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="general_allow_registrations" value="1" @checked(old('general_allow_registrations', $settings['general_allow_registrations'])) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                    {{ __('Allow registration') }}
                </label>
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="signup_require_email_verification" value="1" @checked(old('signup_require_email_verification', $settings['signup_require_email_verification'])) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                    {{ __('Require email verification') }}
                </label>
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="signup_require_phone_verification" value="1" @checked(old('signup_require_phone_verification', $settings['signup_require_phone_verification'])) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                    {{ __('Require phone verification') }}
                </label>
                <p class="text-xs text-amber-600">{{ __('Phone verification has no OTP flow built yet — this stores the preference only and does not currently block signup.') }}</p>
            </div>

            <div class="pt-2 border-t border-slate-100">
                <h4 class="text-sm font-semibold text-slate-900">{{ __('Subscription lifecycle (automatic rules)') }}</h4>
                <p class="text-xs text-slate-500 mb-3">{{ __('Controls how long a subscription stays in each stage before automatically moving to the next — trial → past due → grace period → suspended → cancelled.') }}</p>
                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Trial ending reminder (days before)') }}</label>
                        <input type="number" name="subscription_trial_reminder_days_before" min="1" max="30" required value="{{ old('subscription_trial_reminder_days_before', $settings['subscription_trial_reminder_days_before']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Grace period length (days)') }}</label>
                        <input type="number" name="subscription_grace_period_days" min="0" max="90" required value="{{ old('subscription_grace_period_days', $settings['subscription_grace_period_days']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <p class="text-xs text-slate-400 mt-1">{{ __('Days past due before entering the grace period.') }}</p>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Suspend after grace period (days)') }}</label>
                        <input type="number" name="subscription_suspend_after_grace_days" min="0" max="90" required value="{{ old('subscription_suspend_after_grace_days', $settings['subscription_suspend_after_grace_days']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Cancel after suspended (days)') }}</label>
                        <input type="number" name="subscription_cancel_after_suspended_days" min="0" max="365" required value="{{ old('subscription_cancel_after_suspended_days', $settings['subscription_cancel_after_suspended_days']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    </div>
                </div>
            </div>

            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save Signup settings') }}</button>
        </form>
    </div>

    {{-- ============ Maintenance ============ --}}
    <div x-show="tab === 'maintenance'" x-cloak>
        <form method="POST" action="{{ route('admin.settings.maintenance.update') }}" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-4">
            @csrf
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('Maintenance') }}</h3>
                <p class="text-sm text-slate-500">{{ __('While on, everyone outside the allowed exceptions sees a maintenance page instead of the app.') }}</p>
            </div>

            <label class="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" name="maintenance_mode" value="1" @checked(old('maintenance_mode', $settings['maintenance_mode'])) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                {{ __('Enable maintenance mode now') }}
            </label>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Maintenance message') }}</label>
                <textarea name="maintenance_message" rows="2" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">{{ old('maintenance_message', $settings['maintenance_message']) }}</textarea>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Scheduled maintenance start') }}</label>
                    <input type="datetime-local" name="maintenance_scheduled_start" value="{{ old('maintenance_scheduled_start', $settings['maintenance_scheduled_start']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Scheduled maintenance end') }}</label>
                    <input type="datetime-local" name="maintenance_scheduled_end" value="{{ old('maintenance_scheduled_end', $settings['maintenance_scheduled_end']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>
            <p class="text-xs text-slate-400">{{ __('Both an admin toggle above and this scheduled window can independently switch maintenance mode on — either one being true is enough.') }}</p>

            <label class="flex items-center gap-2 text-sm text-slate-700 pt-2 border-t border-slate-100">
                <input type="checkbox" name="maintenance_allow_super_admin" value="1" @checked(old('maintenance_allow_super_admin', $settings['maintenance_allow_super_admin'])) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                {{ __('Allow Super Admin during maintenance') }}
            </label>

            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save Maintenance settings') }}</button>
        </form>
    </div>

    {{-- ============ Features ============ --}}
    <div x-show="tab === 'features'" x-cloak>
        <form method="POST" action="{{ route('admin.settings.features.update') }}" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-4">
            @csrf
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('Features') }}</h3>
                <p class="text-sm text-slate-500">{{ __('A platform-wide master switch for each module below. Turning one off hides it for every company immediately, regardless of what their plan includes — use this to soft-launch a new module to nobody yet, or to roll one back during an incident. Which companies get an enabled module still depends on their plan (Plans) or a per-company override (Companies).') }}</p>
            </div>

            @php
                $checkedFeatureKeys = old('features', $featureToggles->filter(fn ($t) => $t['enabled'])->keys()->all());
            @endphp
            <div class="divide-y divide-slate-100 rounded-lg border border-slate-100">
                @foreach ($featureToggles as $key => $toggle)
                    <div class="flex items-center justify-between gap-4 px-4 py-3">
                        <span class="text-sm font-medium text-slate-700">{{ $toggle['label'] }}</span>
                        <div class="flex items-center gap-4">
                            <label class="flex items-center gap-2 text-xs text-slate-500">
                                {{ __('Price / month') }}
                                <input type="number" min="0" step="0.01" name="prices[{{ $key }}]" value="{{ old("prices.$key", $toggle['price']) }}" placeholder="{{ __('Contact sales') }}" class="w-28 rounded-lg border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                            </label>
                            <label class="flex items-center gap-2 text-sm text-slate-600">
                                {{ __('Enabled') }}
                                <input type="checkbox" name="features[]" value="{{ $key }}" @checked(in_array($key, $checkedFeatureKeys)) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                            </label>
                        </div>
                    </div>
                @endforeach
            </div>
            <p class="text-xs text-slate-400">{{ __('The price shown here is informational only — it appears on each company\'s Modules marketplace page. Actually granting a module still happens per company, from Companies or the Module requests queue.') }}</p>

            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save Feature settings') }}</button>
        </form>
    </div>

    {{-- ============ Email / SMTP ============ --}}
    <div x-show="tab === 'mail'" x-cloak x-data="{ enabled: {{ old('mail_smtp_enabled', $settings['mail_smtp_enabled']) ? 'true' : 'false' }} }" class="space-y-6">
        <form method="POST" action="{{ route('admin.settings.mail.update') }}" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-4">
            @csrf
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('Email') }}</h3>
                <p class="text-sm text-slate-500">{{ __('The SMTP account outgoing mail is sent through — welcome emails, invoice/quotation sends, payment receipts, overdue reminders, team invites. Off by default, meaning the app falls back to whatever MAIL_MAILER is set to in .env (often "log", i.e. no email is actually sent).') }}</p>
            </div>

            <label class="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" name="mail_smtp_enabled" value="1" x-model="enabled" class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                {{ __('Send email through this SMTP account') }}
            </label>

            <div x-show="enabled" x-cloak class="grid sm:grid-cols-2 gap-4 pt-2 border-t border-slate-100">
                <div class="sm:col-span-2">
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('SMTP host') }}</label>
                    <input type="text" name="mail_smtp_host" value="{{ old('mail_smtp_host', $settings['mail_smtp_host']) }}" placeholder="smtp.example.com" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Port') }}</label>
                    <input type="number" name="mail_smtp_port" min="1" max="65535" value="{{ old('mail_smtp_port', $settings['mail_smtp_port']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Encryption') }}</label>
                    <select name="mail_smtp_encryption" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <option value="tls" @selected(old('mail_smtp_encryption', $settings['mail_smtp_encryption']) === 'tls')>{{ __('TLS (port 587, most common)') }}</option>
                        <option value="ssl" @selected(old('mail_smtp_encryption', $settings['mail_smtp_encryption']) === 'ssl')>{{ __('SSL (port 465)') }}</option>
                        <option value="none" @selected(old('mail_smtp_encryption', $settings['mail_smtp_encryption']) === 'none')>{{ __('None') }}</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Username') }}</label>
                    <input type="text" name="mail_smtp_username" autocomplete="off" value="{{ old('mail_smtp_username', $settings['mail_smtp_username']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Password') }}</label>
                    <input type="password" name="mail_smtp_password" autocomplete="new-password" placeholder="{{ $settings['mail_smtp_password_configured'] ? __('•••••••• (configured — leave blank to keep)') : __('Not configured') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('From address') }}</label>
                    <input type="email" name="mail_from_address" required value="{{ old('mail_from_address', $settings['mail_from_address']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('From name') }}</label>
                    <input type="text" name="mail_from_name" required value="{{ old('mail_from_name', $settings['mail_from_name']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>

            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save Email settings') }}</button>
        </form>

        <div class="bg-white rounded-xl border border-slate-100 p-6 space-y-3">
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('Send a test email') }}</h3>
                <p class="text-sm text-slate-500">{{ __('Save your SMTP settings above first, then confirm they actually work by sending a real test message.') }}</p>
            </div>
            <form method="POST" action="{{ route('admin.settings.mail.test') }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <div class="flex-1 min-w-[220px]">
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Send to') }}</label>
                    <input type="email" name="test_email" required value="{{ old('test_email') }}" placeholder="you@example.com" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-brand-300 hover:text-brand-700">{{ __('Send test email') }}</button>
            </form>
            @error('mail_test')
                <p class="text-sm text-red-600">{{ $message }}</p>
            @enderror
        </div>
    </div>

    {{-- ============ Storage ============ --}}
    <div x-show="tab === 'storage'" x-cloak x-data="{ driver: '{{ old('storage_driver', $settings['storage_driver']) }}' }">
        <form method="POST" action="{{ route('admin.settings.storage.update') }}" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-4">
            @csrf
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('Storage') }}</h3>
                <p class="text-sm text-slate-500">{{ __('Where uploaded files (logos, attachments, letterheads) are stored. S3 credentials are encrypted at rest and never shown again once saved.') }}</p>
            </div>

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Storage driver') }}</label>
                    <select name="storage_driver" x-model="driver" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                        <option value="local">{{ __('Local') }}</option>
                        <option value="s3">{{ __('S3-compatible storage') }}</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Maximum upload size (MB)') }}</label>
                    <input type="number" name="storage_max_upload_size_mb" min="1" max="100" required value="{{ old('storage_max_upload_size_mb', $settings['storage_max_upload_size_mb']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <p class="text-xs text-slate-400 mt-1">{{ __('Enforced on the logo/branding uploads on this settings page.') }}</p>
                </div>
            </div>

            <div x-show="driver === 's3'" x-cloak class="grid sm:grid-cols-2 gap-4 pt-2 border-t border-slate-100">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Access key') }}</label>
                    <input type="password" name="storage_s3_key" autocomplete="new-password" placeholder="{{ $settings['storage_s3_key_configured'] ? __('•••••••• (configured — leave blank to keep)') : __('Not configured') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Secret key') }}</label>
                    <input type="password" name="storage_s3_secret" autocomplete="new-password" placeholder="{{ $settings['storage_s3_secret_configured'] ? __('•••••••• (configured — leave blank to keep)') : __('Not configured') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Region') }}</label>
                    <input type="text" name="storage_s3_region" value="{{ old('storage_s3_region', $settings['storage_s3_region']) }}" placeholder="me-south-1" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Bucket') }}</label>
                    <input type="text" name="storage_s3_bucket" value="{{ old('storage_s3_bucket', $settings['storage_s3_bucket']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Custom endpoint (optional)') }}</label>
                    <input type="url" name="storage_s3_endpoint" value="{{ old('storage_s3_endpoint', $settings['storage_s3_endpoint']) }}" placeholder="https://s3.example.com" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <p class="text-xs text-slate-400 mt-1">{{ __('For S3-compatible providers other than AWS (e.g. DigitalOcean Spaces, Cloudflare R2, MinIO).') }}</p>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Public URL override (optional)') }}</label>
                    <input type="url" name="storage_s3_url" value="{{ old('storage_s3_url', $settings['storage_s3_url']) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                </div>
            </div>

            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save Storage settings') }}</button>
        </form>
    </div>

    {{-- ============ Integrations ============ --}}
    <div x-show="tab === 'integrations'" x-cloak>
        <form method="POST" action="{{ route('admin.settings.integrations.update') }}" class="bg-white rounded-2xl border border-slate-100 shadow-sm p-6 space-y-4">
            @csrf
            <div>
                <h3 class="font-semibold text-slate-900 mb-1">{{ __('Wathq (Ministry of Commerce)') }}</h3>
                <p class="text-sm text-slate-500">{{ __('One subscription, shared by every company on the platform, used for the "Verify via Wathq" buttons on Client/Supplier forms — Commercial Registration lookups and Saudi National Address lookups. The key is encrypted at rest and never shown again once saved.') }}</p>
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Wathq API key') }}</label>
                <input type="password" name="wathq_api_key" autocomplete="new-password" placeholder="{{ $settings['wathq_api_key_configured'] ? __('•••••••• (configured — leave blank to keep)') : __('Not configured') }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
                <p class="text-xs text-slate-400 mt-1">{{ __('From your account at developer.wathq.sa. Until a key is saved here, companies can still enter CR numbers and addresses manually — only the auto-pull/verify button needs this.') }}</p>
            </div>

            <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save Integrations settings') }}</button>
        </form>
    </div>

    {{-- ============ System ============ --}}
    <div x-show="tab === 'system'" x-cloak class="space-y-6">
        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h3 class="font-semibold text-slate-900 mb-1">{{ __('System') }}</h3>
            <p class="text-sm text-slate-500">{{ __('Application version') }}: <span class="font-mono font-semibold text-slate-700">{{ $appVersion }}</span></p>
        </div>

        <div class="bg-white rounded-xl border border-slate-100 p-6">
            <h3 class="font-semibold text-slate-900 mb-4">{{ __('Cache management') }}</h3>
            <div class="grid sm:grid-cols-2 gap-3">
                @foreach ([
                    'cache-clear' => __('Clear application cache'),
                    'config-cache' => __('Cache configuration'),
                    'route-cache' => __('Cache routes'),
                    'view-cache' => __('Cache views'),
                ] as $action => $label)
                    <form method="POST" action="{{ route('admin.settings.system.run', $action) }}">
                        @csrf
                        <button type="submit" class="w-full rounded-lg border border-slate-200 px-4 py-2.5 text-sm font-semibold text-slate-600 hover:border-brand-300 hover:text-brand-700">{{ $label }}</button>
                    </form>
                @endforeach
            </div>
        </div>
    </div>

        </div>
    </div>
</div>
@endsection
