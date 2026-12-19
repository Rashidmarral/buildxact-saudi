@extends('layouts.app')

@section('title', __('Price Lists'))

@section('content')
@if (session('status'))<div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>@endif
<p class="text-sm text-slate-500 mb-6">{{ __('Give different customers different prices (wholesale, VIP, contract). Assign a list on the client record; when you pick an item on an invoice or quotation for that client, the list price is filled in instead of the standard price — you can still change it on the line.') }}</p>

<form method="POST" action="{{ route('app.price-lists.store') }}" class="bg-white rounded-xl border border-slate-100 p-4 mb-6 flex flex-wrap items-end gap-3">
    @csrf
    <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('New price list') }}</label><input name="name" required maxlength="120" placeholder="{{ __('e.g. Wholesale') }}" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <div><label class="block text-xs font-semibold uppercase text-slate-500">{{ __('Notes') }}</label><input name="notes" maxlength="255" class="mt-1 rounded-lg border border-slate-200 text-sm"></div>
    <button class="rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Create') }}</button>
</form>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($lists->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No price lists yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="text-left text-slate-500 border-b border-slate-100"><th class="px-6 py-3 font-medium">{{ __('Name') }}</th><th class="px-6 py-3 font-medium">{{ __('Priced items') }}</th><th class="px-6 py-3 font-medium">{{ __('Clients') }}</th><th class="px-6 py-3 font-medium">{{ __('Status') }}</th><th class="px-6 py-3"></th></tr></thead>
            <tbody>
            @foreach ($lists as $l)
                <tr class="border-b border-slate-50 last:border-0">
                    <td class="px-6 py-3 font-medium"><a class="text-brand-700 hover:underline" href="{{ route('app.price-lists.edit', $l) }}">{{ $l->name }}</a></td>
                    <td class="px-6 py-3">{{ $l->prices_count }}</td><td class="px-6 py-3">{{ $l->clients_count }}</td>
                    <td class="px-6 py-3">{{ $l->is_active ? __('Active') : __('Inactive') }}</td>
                    <td class="px-6 py-3 text-end"><form method="POST" action="{{ route('app.price-lists.destroy', $l) }}" class="inline" data-confirm="{{ __('Delete this price list? Its clients go back to standard prices.') }}">@csrf @method('DELETE')<button class="text-xs font-semibold text-red-600 hover:underline">{{ __('Delete') }}</button></form></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
