@extends('layouts.app')

@section('title', __('Contra settlements'))

@section('content')
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <div>
        <h1 class="text-xl font-bold text-slate-900">{{ __('Contra settlements') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('Offset what a customer owes you against what you owe them as a supplier — no cash moves.') }}</p>
    </div>
    <a href="{{ route('app.contra-settlements.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('New offset') }}</a>
</div>

<div class="overflow-x-auto rounded-xl border border-slate-100 bg-white">
    <table class="w-full text-sm">
        <thead><tr class="border-b border-slate-100 bg-slate-50/60 text-slate-500">
            <th class="px-4 py-3 text-start font-medium">{{ __('Reference') }}</th>
            <th class="px-4 py-3 text-start font-medium">{{ __('Date') }}</th>
            <th class="px-4 py-3 text-start font-medium">{{ __('Customer') }}</th>
            <th class="px-4 py-3 text-start font-medium">{{ __('Supplier') }}</th>
            <th class="px-4 py-3 text-end font-medium">{{ __('Amount') }}</th>
            <th class="px-4 py-3 text-start font-medium">{{ __('Status') }}</th>
        </tr></thead>
        <tbody>
        @forelse ($settlements as $s)
            <tr class="border-b border-slate-50 last:border-0 hover:bg-slate-50 {{ $s->status === 'void' ? 'opacity-60' : '' }}">
                <td class="px-4 py-3"><a href="{{ route('app.contra-settlements.show', $s) }}" class="font-semibold text-brand-700 hover:underline">{{ $s->reference() }}</a></td>
                <td class="px-4 py-3">{{ $s->date->format('Y-m-d') }}</td>
                <td class="px-4 py-3">{{ $s->client->name }}</td>
                <td class="px-4 py-3">{{ $s->supplier->name }}</td>
                <td class="px-4 py-3 text-end">{{ \App\Support\Money::format($s->amount) }}</td>
                <td class="px-4 py-3">{{ $s->status === 'void' ? __('Void') : __('Issued') }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="px-4 py-8 text-center text-slate-500">{{ __('No offsets yet.') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $settlements->links() }}</div>
@endsection
