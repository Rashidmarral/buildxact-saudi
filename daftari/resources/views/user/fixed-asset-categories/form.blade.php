@extends('layouts.app')

@section('title', $category->exists ? __('Edit Fixed Asset Category') : __('New Fixed Asset Category'))

@section('content')
<div class="max-w-xl">
    <h1 class="text-xl font-bold text-slate-900 mb-6">{{ $category->exists ? __('Edit Fixed Asset Category') : __('New Fixed Asset Category') }}</h1>

    <form method="POST" action="{{ $category->exists ? route('app.fixed-asset-categories.update', $category) : route('app.fixed-asset-categories.store') }}" class="bg-white rounded-xl border border-slate-100 p-6 space-y-5">
        @csrf
        @if ($category->exists) @method('PUT') @endif

        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Category name') }}</label>
            <input type="text" name="name" value="{{ old('name', $category->name) }}" required autofocus class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
            @error('name')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
        </div>
        <div>
            <label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Name (Arabic)') }}</label>
            <input type="text" name="name_ar" value="{{ old('name_ar', $category->name_ar) }}" dir="rtl" class="mt-1 w-full rounded-lg border border-slate-200 focus:border-brand-500 focus:ring-brand-500">
        </div>
        <div>
            <label class="flex items-center gap-2 text-sm font-medium text-slate-700">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $category->exists ? $category->is_active : true)) class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                {{ __('Active') }}
            </label>
            <p class="text-xs text-slate-400 mt-1">{{ __('Inactive categories stay on past assets but no longer appear when registering a new one.') }}</p>
        </div>

        <div class="flex items-center gap-3 pt-2">
            <button type="submit" class="rounded-lg bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-brand-700">{{ $category->exists ? __('Save changes') : __('Add category') }}</button>
            <a href="{{ route('app.fixed-asset-categories.index') }}" class="text-sm text-slate-500 hover:text-slate-700">{{ __('Cancel') }}</a>
        </div>
    </form>
</div>
@endsection
