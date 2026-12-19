@extends('layouts.app')

@section('title', __('Email templates'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Email templates') }}</h1>
    <p class="text-sm text-slate-500 mt-1 max-w-3xl">{{ __('Write your own subject and opening message for the emails your customers receive. The details table, the pay/respond button and the sign-off stay as they are. Use the {placeholders} shown under each template. Leave a template alone to keep the built-in wording.') }}</p>
</div>

@if (session('status'))
    <div class="mb-6 rounded-xl border border-emerald-100 bg-emerald-50 p-4 text-sm text-emerald-700">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="mb-6 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
@endif

<div class="space-y-6">
    @foreach ($definitions as $key => $def)
        @php($row = $saved->get($key))
        <section id="{{ $key }}" class="bg-white rounded-xl border border-slate-100 p-6">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                <h2 class="font-semibold text-slate-900">{{ $def['label'] }}</h2>
                <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $row ? 'bg-brand-50 text-brand-700' : 'bg-slate-100 text-slate-500' }}">{{ $row ? __('Customised') : __('Built-in wording') }}</span>
            </div>
            <form method="POST" action="{{ route('app.email-templates.update', $key) }}" class="space-y-4">
                @csrf @method('PUT')
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Subject') }}</label>
                    <input type="text" name="subject" maxlength="200" required value="{{ old('subject', $row?->subject ?? $def['subject']) }}" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Opening message') }}</label>
                    <textarea name="body" rows="5" maxlength="5000" required class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ old('body', $row?->body ?? $def['body']) }}</textarea>
                </div>
                <p class="text-xs text-slate-400">{{ __('Available placeholders') }}:
                    @foreach ($def['placeholders'] as $ph)<code class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-600">{{ '{'.$ph.'}' }}</code> @endforeach
                </p>
                <div class="flex items-center gap-3">
                    <button type="submit" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save') }}</button>
                </div>
            </form>
            @if ($row)
                <form method="POST" action="{{ route('app.email-templates.reset', $key) }}" class="mt-3" data-confirm="{{ __('Go back to the built-in wording for this email?') }}">
                    @csrf @method('DELETE')
                    <button type="submit" class="text-sm font-semibold text-red-600 hover:underline">{{ __('Restore built-in wording') }}</button>
                </form>
            @endif
        </section>
    @endforeach
</div>
@endsection
