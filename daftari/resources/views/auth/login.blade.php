@extends('layouts.auth')

@section('title', __('Log in'))

@section('content')
<h1 class="text-2xl font-extrabold tracking-tight text-slate-900">{{ __('Log in to Daftari') }}</h1>
<p class="mt-1 text-sm text-slate-500">{{ __('Welcome back — enter your details to continue.') }}</p>

@if (session('status'))
    <div class="mt-4 flex items-start gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
        <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-500 text-[11px] font-bold text-white">✓</span>
        <span>{{ session('status') }}</span>
    </div>
@endif

<form method="POST" action="{{ route('login') }}" class="mt-7 space-y-5" x-data="{ show: false, busy: false }" @submit="busy = true">
    @csrf
    <div>
        <label for="email" class="block text-sm font-medium text-slate-700">{{ __('Email') }}</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username" placeholder="{{ __('you@example.com') }}" class="auth-input @error('email') !border-red-400 ring-2 ring-red-200 @enderror">
    </div>
    <div>
        <div class="flex items-center justify-between">
            <label for="password" class="block text-sm font-medium text-slate-700">{{ __('Password') }}</label>
            <a href="{{ route('password.request') }}" class="text-xs font-semibold text-brand-700 hover:underline">{{ __('Forgot password?') }}</a>
        </div>
        <div class="relative">
            <input id="password" :type="show ? 'text' : 'password'" name="password" required autocomplete="current-password" class="auth-input pe-16">
            <button type="button" @click="show = !show" class="absolute inset-y-0 end-0 mt-1 flex items-center px-3.5 text-xs font-semibold text-slate-400 hover:text-brand-700" x-text="show ? @js(__('Hide')) : @js(__('Show'))">{{ __('Show') }}</button>
        </div>
    </div>
    <label class="flex items-center gap-2 text-sm text-slate-600">
        <input type="checkbox" name="remember" class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
        {{ __('Remember me') }}
    </label>
    <button type="submit" class="auth-btn" :class="busy && 'pointer-events-none opacity-70'">
        <span>{{ __('Log in') }}</span>
        <svg class="h-4 w-4 rtl:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M3 10a.75.75 0 01.75-.75h10.69l-3.22-3.22a.75.75 0 111.06-1.06l4.5 4.5a.75.75 0 010 1.06l-4.5 4.5a.75.75 0 11-1.06-1.06l3.22-3.22H3.75A.75.75 0 013 10z" clip-rule="evenodd"/></svg>
    </button>
</form>

<p class="mt-7 text-center text-sm text-slate-500">
    {{ __("Don't have an account?") }}
    <a href="{{ route('register') }}" class="font-semibold text-brand-700 hover:underline">{{ __('Start a free trial') }}</a>
</p>

@if ($demoEnabled)
    <div class="mt-6 border-t border-slate-100 pt-6 text-center">
        <p class="mb-3 text-xs text-slate-400">{{ __('Just want to look around?') }}</p>
        <form method="POST" action="{{ route('demo.login') }}">
            @csrf
            <button type="submit" class="auth-btn-ghost w-full">{{ __('Try the demo') }}</button>
        </form>
    </div>
@endif
@endsection
