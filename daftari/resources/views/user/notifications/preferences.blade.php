@extends('layouts.app')

@section('title', __('Notification preferences'))

@section('content')
<div class="mb-6 flex flex-wrap items-center justify-between gap-3">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('Notification preferences') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Choose, for each kind of alert, whether you see it in the bell, get it by email, both or neither. This only affects you.') }}</p>
    </div>
    <a href="{{ route('app.notifications.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back to notifications') }}</a>
</div>

@if (session('status'))
    <div class="mb-6 rounded-xl border border-emerald-100 bg-emerald-50 p-4 text-sm text-emerald-700">{{ session('status') }}</div>
@endif

<form method="POST" action="{{ route('app.notification-preferences.update') }}" class="bg-white rounded-xl border border-slate-100 overflow-hidden">
    @csrf @method('PUT')
    <table class="w-full text-sm">
        <thead>
            <tr class="text-slate-500 border-b border-slate-100 bg-slate-50/60">
                <th class="py-3 px-5 font-medium text-start">{{ __('Alert type') }}</th>
                <th class="py-3 px-5 font-medium text-center w-28">{{ __('In-app bell') }}</th>
                <th class="py-3 px-5 font-medium text-center w-28">{{ __('Email') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($categories as $key => [$label, $help])
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="py-4 px-5">
                        <div class="font-medium text-slate-900">{{ $label }}</div>
                        <div class="text-xs text-slate-400 mt-0.5">{{ $help }}</div>
                    </td>
                    <td class="py-4 px-5 text-center"><input type="checkbox" name="prefs[{{ $key }}][app]" value="1" class="rounded border-slate-300" @checked($user->wantsNotification($key, 'app'))></td>
                    <td class="py-4 px-5 text-center"><input type="checkbox" name="prefs[{{ $key }}][email]" value="1" class="rounded border-slate-300" @checked($user->wantsNotification($key, 'email'))></td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <div class="flex items-center justify-between gap-3 px-5 py-4 border-t border-slate-100">
        <p class="text-xs text-slate-400">{{ __('Emails go to :email.', ['email' => $user->email]) }}</p>
        <button type="submit" class="rounded-lg bg-brand-600 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save preferences') }}</button>
    </div>
</form>
@endsection
