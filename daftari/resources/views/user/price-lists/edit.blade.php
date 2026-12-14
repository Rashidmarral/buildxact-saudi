@extends('layouts.app')

@section('title', $list->name)

@section('content')
@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif
@error('breaks')<div class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ $message }}</div>@enderror
<form method="POST" action="{{ route('app.price-lists.update', $list) }}" class="space-y-6">
    @csrf @method('PUT')
    <div class="bg-white rounded-xl border border-slate-100 p-6 grid sm:grid-cols-3 gap-4">
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Name') }}</label><input name="name" required value="{{ old('name', $list->name) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm"></div>
        <div><label class="block text-sm font-medium text-slate-700">{{ __('Notes') }}</label><input name="notes" value="{{ old('notes', $list->notes) }}" class="mt-1 w-full rounded-lg border border-slate-200 text-sm"></div>
        <label class="flex items-center gap-2 text-sm text-slate-700 mt-6"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" class="rounded border-slate-300" @checked(old('is_active', $list->is_active))> {{ __('Active') }}</label>
    </div>
    <div class="bg-white rounded-xl border border-slate-100">
        <p class="px-6 py-3 text-xs text-slate-500 border-b border-slate-100">{{ __('Leave a price empty to use the item\'s standard price for this list.') }} {{ __('Quantity breaks are written as minimum quantity : unit price, for example 10:45, 100:42 — buying 10 or more costs 45 each, 100 or more costs 42.') }}</p>
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100"><th class="px-6 py-3 font-medium">{{ __('Item') }}</th><th class="px-6 py-3 font-medium text-end">{{ __('Standard price') }}</th><th class="px-6 py-3 font-medium text-end">{{ __('List price') }}</th><th class="px-6 py-3 font-medium text-end">{{ __('Quantity breaks') }}</th></tr></thead>
            <tbody>
            @foreach ($items as $item)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-6 py-2">{{ $item->display_name }}</td>
                    <td class="px-6 py-2 text-end text-slate-500">{{ number_format((float) $item->unit_price, 2) }}</td>
                    <td class="px-6 py-2 text-end"><input type="number" step="0.01" min="0" name="prices[{{ $item->id }}]" value="{{ old('prices.'.$item->id, $prices[$item->id] ?? '') }}" class="w-32 rounded-lg border border-slate-200 text-sm text-end"></td>
                    <td class="px-6 py-2 text-end"><input type="text" name="breaks[{{ $item->id }}]" value="{{ old('breaks.'.$item->id, $breakText[$item->id] ?? '') }}" placeholder="10:45, 100:42" class="w-44 rounded-lg border border-slate-200 text-sm text-end"></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div class="flex gap-3">
        <button class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Save') }}</button>
        <a href="{{ route('app.price-lists.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600">{{ __('Back') }}</a>
    </div>
</form>
@endsection
