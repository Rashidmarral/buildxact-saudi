@extends('layouts.app')

@section('title', __('Approvals inbox'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-semibold text-slate-900">{{ __('Approvals inbox') }}</h1>
    <p class="mt-1 text-sm text-slate-500">{{ __('Everything waiting for approval across the app, oldest first. Open an item to approve or reject it there — you cannot approve your own submissions when others can.') }}</p>
</div>

<div class="mb-6 flex flex-wrap gap-2">
    @forelse ($counts as $label => $n)
        <span class="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">{{ $label }}: {{ $n }}</span>
    @empty
    @endforelse
</div>

<div class="rounded-xl border border-slate-100 bg-white">
    @if ($items->isEmpty())
        <p class="px-6 py-10 text-center text-sm text-slate-500">{{ __('Nothing is waiting for approval.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead><tr class="border-b border-slate-100 text-slate-500">
                <th class="px-5 py-3 text-start font-medium">{{ __('Type') }}</th>
                <th class="px-5 py-3 text-start font-medium">{{ __('Reference') }}</th>
                <th class="px-5 py-3 text-start font-medium">{{ __('Party / description') }}</th>
                <th class="px-5 py-3 text-start font-medium">{{ __('Date') }}</th>
                <th class="px-5 py-3 text-end font-medium">{{ __('Amount') }}</th>
                <th class="px-5 py-3"></th>
            </tr></thead>
            <tbody>
            @foreach ($items as $r)
                <tr class="border-b border-slate-50">
                    <td class="px-5 py-2.5">{{ $r['label'] }}</td>
                    <td class="px-5 py-2.5 font-medium">{{ $r['ref'] }}</td>
                    <td class="px-5 py-2.5 text-slate-600">{{ $r['party'] ?? '—' }}</td>
                    <td class="px-5 py-2.5 text-slate-500">{{ $r['date']?->format('Y-m-d') ?? '—' }}</td>
                    <td class="px-5 py-2.5 text-end tabular-nums">{{ number_format($r['amount'], 2) }}</td>
                    <td class="px-5 py-2.5 text-end">
                        @if ($r['mine'])<span class="me-2 text-xs text-slate-400">{{ __('Submitted by you') }}</span>@endif
                        <a href="{{ $r['url'] }}" class="text-brand-700 hover:underline">{{ __('Open') }}</a>
                    </td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="font-semibold">
                <td class="px-5 py-3" colspan="4">{{ __('TOTAL') }} ({{ $items->count() }})</td>
                <td class="px-5 py-3 text-end tabular-nums">{{ number_format($total, 2) }}</td>
                <td></td>
            </tr></tfoot>
        </table>
    @endif
</div>
@endsection
