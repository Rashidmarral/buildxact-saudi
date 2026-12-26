<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Support\Locales::dir(app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Daftari</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @php
        $__branding = \App\Support\PlatformBranding::all();
    @endphp
    @include('partials.branding-overrides')
</head>
<body class="min-h-screen bg-slate-50 text-slate-800 antialiased">
    @php
        $__authLogo = ($__branding['login_logo_path'] ?? null) ? Storage::url($__branding['login_logo_path']) : null;
    @endphp
    <div class="grid min-h-screen lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)]">

        {{-- Brand panel (large screens) --}}
        <aside class="relative hidden overflow-hidden bg-gradient-to-br from-brand-900 via-brand-800 to-brand-950 text-white lg:flex lg:flex-col lg:justify-between lg:p-12">
            <div class="bg-grid pointer-events-none absolute inset-0 opacity-20 [mask-image:radial-gradient(ellipse_80%_70%_at_30%_20%,black,transparent)]"></div>
            <div class="pointer-events-none absolute -bottom-32 -end-24 h-96 w-96 rounded-full bg-brand-400/20 blur-3xl"></div>
            <div class="pointer-events-none absolute -top-24 start-10 h-72 w-72 rounded-full bg-accent-400/10 blur-3xl"></div>

            <a href="{{ route('home') }}" class="relative flex items-center gap-3 text-xl font-bold">
                @if ($__authLogo)
                    <img src="{{ $__authLogo }}" alt="{{ $__branding['name'] }}" class="h-10 w-10 rounded-xl object-cover shadow-glow">
                @else
                    <span class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-white/10 text-white ring-1 ring-white/20 backdrop-blur">د</span>
                @endif
                {{ $__branding['name'] }}
            </a>

            <div class="relative max-w-lg">
                <h2 class="text-3xl font-extrabold leading-tight tracking-tight xl:text-4xl">{{ __('Run your Saudi business with confidence') }}</h2>
                <p class="mt-4 text-base leading-relaxed text-brand-100">{{ __('Invoicing, VAT, payroll and accounting — built for Saudi businesses.') }}</p>

                <ul class="mt-8 space-y-4 text-sm">
                    @foreach ([
                        __('ZATCA Phase 2 e-invoicing (Fatoora) with QR codes'),
                        __('VAT returns and Saudi-ready financial reports'),
                        __('Arabic and English, with full right-to-left support'),
                        __('POS, inventory, projects and payroll in one place'),
                    ] as $point)
                        <li class="flex items-start gap-3">
                            <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-400/20 text-xs font-bold text-emerald-300 ring-1 ring-emerald-300/30">✓</span>
                            <span class="text-brand-50">{{ $point }}</span>
                        </li>
                    @endforeach
                </ul>
            </div>

            <p class="relative text-xs text-brand-200">&copy; {{ date('Y') }} {{ $__branding['name'] }}</p>
        </aside>

        {{-- Form column --}}
        <main class="relative flex flex-col items-center justify-center overflow-hidden px-4 py-10 sm:px-8">
            <div class="bg-grid pointer-events-none absolute inset-0 opacity-60 [mask-image:radial-gradient(ellipse_70%_50%_at_50%_0%,black,transparent)] lg:hidden"></div>

            <a href="{{ route('home') }}" class="relative mb-8 flex items-center gap-2 text-xl font-bold text-brand-800 lg:hidden">
                @if ($__authLogo)
                    <img src="{{ $__authLogo }}" alt="{{ $__branding['name'] }}" class="h-9 w-9 rounded-xl object-cover shadow-glow">
                @else
                    <span class="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-gradient-to-br from-brand-500 to-brand-700 text-white shadow-glow">د</span>
                @endif
                {{ $__branding['name'] }}
            </a>

            <div class="relative w-full max-w-md animate-fade-up rounded-3xl border border-slate-100 bg-white p-7 shadow-card-hover sm:p-9">
                @include('partials.flash', ['skipToasts' => true])

                @yield('content')
            </div>

            <div class="relative mt-6 flex items-center gap-4 text-sm text-slate-500">
                <a href="{{ route('locale.switch', app()->getLocale() === 'ar' ? 'en' : 'ar') }}" class="transition-colors hover:text-brand-700">
                    {{ app()->getLocale() === 'ar' ? 'View in English' : 'عرض بالعربية' }}
                </a>
            </div>
        </main>
    </div>
@include('partials.dialog-labels')
</body>
</html>
