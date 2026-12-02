@extends('layouts.app')

@section('title', __('Fixed Asset Categories'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h2 class="text-lg font-semibold text-slate-900">{{ __('Fixed Asset Categories') }}</h2>
        <p class="text-sm text-slate-500 mt-1">{{ __('Manage the categories fixed assets are classified under — Vehicles, Equipment, Furniture, and any of your own.') }}</p>
    </div>
    <a href="{{ route('app.fixed-asset-categories.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">+ {{ __('Add category') }}</a>
</div>

<form method="GET" class="bg-white rounded-xl border border-slate-100 p-4 mb-6 flex flex-wrap items-center gap-3">
    <input type="text" name="search" value="{{ request('search') }}" placeholder="{{ __('Search by name') }}" class="flex-1 min-w-[12rem] rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
    <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Search') }}</button>
    @if (request('search'))
        <a href="{{ route('app.fixed-asset-categories.index') }}" class="text-sm text-slate-400 hover:text-slate-600">{{ __('Clear') }}</a>
    @endif
</form>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($categories->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No fixed asset categories yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium">{{ __('Category name') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Assets') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Status') }}</th>
                    <th class="px-6 py-3"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($categories as $category)
                    <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50">
                        <td class="px-6 py-3 font-medium text-slate-800">
                            {{ $category->name }}
                            @if ($category->name_ar)
                                <span class="block text-xs text-slate-400" dir="rtl">{{ $category->name_ar }}</span>
                            @endif
                        </td>
                        <td class="px-6 py-3 text-slate-500 tabular-nums">{{ $category->fixed_assets_count }}</td>
                        <td class="px-6 py-3">
                            @if ($category->is_active)
                                <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-600">{{ __('Active') }}</span>
                            @else
                                <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-500">{{ __('Inactive') }}</span>
                            @endif
                        </td>
                        <td class="px-6 py-3 text-right space-x-2 rtl:space-x-reverse">
                            <a href="{{ route('app.fixed-asset-categories.edit', $category) }}" class="text-sm text-brand-700 hover:underline">{{ __('Edit') }}</a>
                            <form method="POST" action="{{ route('app.fixed-asset-categories.destroy', $category) }}" class="inline" onsubmit="return confirm('{{ __('Delete this category?') }}')">
                                @csrf @method('DELETE')
                                <button type="submit" class="text-sm text-red-600 hover:underline">{{ __('Delete') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
@include('partials.pagination', ['paginator' => $categories])
@endsection
