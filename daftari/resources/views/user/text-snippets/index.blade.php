@extends('layouts.app')

@section('title', __('Saved text'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Saved text') }}</h1>
    <p class="text-sm text-slate-500 mt-1 max-w-3xl">{{ __('Wording you use again and again — payment terms, bank details, delivery conditions. Pick one from the "Insert saved text" list above the Notes box on an invoice, quotation, bill or purchase order.') }}</p>
</div>

@if ($errors->any())
    <div class="mb-6 rounded-xl border border-red-100 bg-red-50 p-4 text-sm text-red-700">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
@endif

<div class="space-y-6">
    <section class="bg-white rounded-xl border border-slate-100 p-6">
        <h2 class="font-semibold text-slate-900 mb-4">{{ __('New snippet') }}</h2>
        <form method="POST" action="{{ route('app.text-snippets.store') }}" class="space-y-3">
            @csrf
            <input type="text" name="title" maxlength="100" required placeholder="{{ __('Title, e.g. Payment within 14 days') }}" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            <textarea name="body" rows="3" maxlength="2000" required placeholder="{{ __('The text to insert') }}" class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500"></textarea>
            <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save snippet') }}</button>
        </form>
    </section>

    @foreach ($snippets as $snippet)
        <section class="bg-white rounded-xl border border-slate-100 p-6">
            <form method="POST" action="{{ route('app.text-snippets.update', $snippet) }}" class="space-y-3">
                @csrf @method('PUT')
                <input type="text" name="title" maxlength="100" required value="{{ $snippet->title }}" class="w-full rounded-lg border border-slate-200 font-medium focus:border-brand-500 focus:ring-brand-500">
                <textarea name="body" rows="3" maxlength="2000" required class="w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">{{ $snippet->body }}</textarea>
                <div class="flex items-center gap-3">
                    <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Save') }}</button>
                    <button type="submit" form="del-snippet-{{ $snippet->id }}" data-confirm="{{ __('Delete this snippet?') }}" class="text-sm font-medium text-red-600 hover:underline">{{ __('Delete') }}</button>
                </div>
            </form>
            <form id="del-snippet-{{ $snippet->id }}" method="POST" action="{{ route('app.text-snippets.destroy', $snippet) }}" class="hidden">@csrf @method('DELETE')</form>
        </section>
    @endforeach
</div>
@endsection
