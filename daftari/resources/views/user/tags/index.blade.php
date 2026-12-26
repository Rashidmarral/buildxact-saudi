@extends('layouts.app')

@section('title', __('Tags'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Tags') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Labels you put on clients, suppliers, items, invoices and bills. Add them on each record and filter the lists by tag.') }}</p>
</div>
<div class="bg-white rounded-xl border border-slate-100 overflow-hidden">
    <table class="w-full text-sm">
        <thead><tr class="text-slate-500 border-b border-slate-100 bg-slate-50/60">
            <th class="py-3 px-4 font-medium text-start">{{ __('Tag') }}</th>
            <th class="py-3 px-4 font-medium text-start">{{ __('Used on') }}</th>
            <th class="py-3 px-4 font-medium text-start">{{ __('Colour') }}</th>
            <th class="py-3 px-4"></th>
        </tr></thead>
        <tbody>
        @forelse ($tags as $tag)
            <tr class="border-b border-slate-50">
                <td class="py-3 px-4 font-medium">{{ $tag->name }}</td>
                <td class="py-3 px-4">{{ $counts[$tag->id] ?? 0 }}</td>
                <td class="py-3 px-4">
                    <form method="POST" action="{{ route('app.tags.update', $tag) }}" class="flex gap-2">
                        @csrf @method('PUT')
                        <select name="color" class="rounded-lg border border-slate-200 text-xs">
                            @foreach (\App\Models\Tag::COLORS as $c)
                                <option value="{{ $c }}" @selected($tag->color === $c)>{{ __(ucfirst($c)) }}</option>
                            @endforeach
                        </select>
                        <button class="rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-600">{{ __('Save') }}</button>
                    </form>
                </td>
                <td class="py-3 px-4 text-end">
                    <form method="POST" action="{{ route('app.tags.destroy', $tag) }}" data-confirm="{{ __('Delete this tag? It will be removed from every record.') }}">
                        @csrf @method('DELETE')
                        <button class="text-xs font-semibold text-red-600 hover:underline">{{ __('Delete') }}</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="4" class="py-10 text-center text-slate-400">{{ __('No tags yet. Open an invoice, bill, client, supplier or item and add some.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
