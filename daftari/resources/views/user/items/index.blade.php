@extends('layouts.app')

@section('title', __('Items'))

@section('content')
@include('user.partials.saved-views')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <p class="text-sm text-slate-500">{{ __('Your reusable catalog of products and services.') }}</p>
    <div class="flex items-center gap-2">
        <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Export CSV') }}</a>
        @if (auth()->user()->isOwner())<a href="{{ route('app.merge.show', 'item') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Merge duplicates') }}</a>@endif
        <a href="{{ route('app.items.import') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Import CSV') }}</a>
        <a href="{{ route('app.items.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New item') }}</a>
    </div>
</div>

@if ($categories->isNotEmpty() || request('category'))
    <form method="GET" class="mb-3 flex flex-wrap items-center gap-2 text-sm">
        @foreach (request()->except(['category', 'page']) as $key => $value)
            @if (is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
        @endforeach
        <label class="text-slate-500">{{ __('Category') }}</label>
        <select name="category" onchange="this.form.submit()" class="rounded-lg border border-slate-200 py-1.5 text-sm">
            <option value="">{{ __('All categories') }}</option>
            @foreach ($categories as $category)
                <option value="{{ $category }}" @selected(strtolower((string) request('category')) === strtolower($category))>{{ $category }}</option>
            @endforeach
            <option value="__none" @selected(request('category') === '__none')>{{ __('No category') }}</option>
        </select>
    </form>
@endif

@if ($items->isEmpty())
    <div class="bg-white rounded-xl border border-slate-100">
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No items yet.') }}</p>
    </div>
@else
    <div x-data="bulkSelect()">
        @include('user.partials.bulk-actions-toolbar', [
            'formId' => 'bulk-items',
            'exportRoute' => route('app.items.bulk-export'),
            'labelsRoute' => route('app.items.labels'),
            'extraActions' => [['route' => route('app.items.bulk-price'), 'label' => __('Update prices')], ['route' => route('app.items.bulk-edit'), 'label' => __('Bulk edit')]],
            'destroyRoute' => route('app.items.bulk-destroy'),
            'destroyLabel' => __('Delete selected'),
            'destroyConfirm' => __('Delete the selected items? Items already used on a document will be skipped.'),
        ])

        <x-list-toolbar :server-search="true" tag-type="item">
        <div class="bg-white rounded-xl border border-slate-100">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-slate-500 border-b border-slate-100">
                        <th class="w-10 px-6 py-3"><input type="checkbox" :checked="allChecked" @change="toggleAll($event.target.checked)"></th>
                        <th class="px-6 py-3 font-medium">{{ __('Name') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Unit price') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('VAT rate') }}</th>
                        <th class="px-6 py-3 font-medium">{{ __('Status') }}</th>
                        <th class="px-6 py-3"></th>
                    </tr>
                </thead>
                <tbody x-ref="rows">
                    @foreach ($items as $item)
                        <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50" data-row-id="{{ $item->id }}">
                            <td class="px-6 py-3"><input type="checkbox" :checked="selected.includes('{{ $item->id }}')" @change="toggleOne('{{ $item->id }}', $event.target.checked)"></td>
                            <td class="px-6 py-3 font-medium text-slate-800">{{ $item->display_name }}</td>
                            <td class="px-6 py-3 text-slate-500">{{ \App\Support\Money::format($item->unit_price) }}</td>
                            <td class="px-6 py-3 text-slate-500">{{ rtrim(rtrim(number_format($item->vat_rate, 2), '0'), '.') }}%</td>
                            <td class="px-6 py-3">
                                @if ($item->is_active)
                                    <span class="text-brand-700">{{ __('Active') }}</span>
                                @else
                                    <span class="text-slate-400">{{ __('Inactive') }}</span>
                                @endif
                            </td>
                            <td class="px-6 py-3">
                                <x-row-actions>
                                    <x-icon-button menu href="{{ route('app.items.edit', $item) }}" icon="pencil" title="{{ __('Edit') }}" />
                                    <form method="POST" action="{{ route('app.items.destroy', $item) }}" data-confirm="{{ __('Delete this item?') }}">
                                        @csrf @method('DELETE')
                                        <x-icon-button menu type="submit" icon="trash" color="red" title="{{ __('Delete') }}" />
                                    </form>
                                </x-row-actions>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        </x-list-toolbar>
    </div>
@endif

@include('partials.pagination', ['paginator' => $items])
@endsection
