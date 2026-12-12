@extends('layouts.app')

@section('title', __('Prepaid & Deferred Schedules'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <p class="text-sm text-slate-500">{{ __('Spread a prepaid expense or deferred revenue over several months — each month\'s share is posted to the ledger automatically.') }}</p>
    <a href="{{ route('app.amortization-schedules.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('+ New schedule') }}</a>
</div>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($schedules->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No schedules yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium">{{ __('Title') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Type') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Total') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Recognised') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Starts') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($schedules as $schedule)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-6 py-3 font-medium"><a class="text-brand-700 hover:underline" href="{{ route('app.amortization-schedules.show', $schedule) }}">{{ $schedule->title }}</a></td>
                        <td class="px-6 py-3">{{ $schedule->isPrepaid() ? __('Prepaid expense') : __('Deferred revenue') }}</td>
                        <td class="px-6 py-3 text-end">{{ number_format((float) $schedule->total_amount, 2) }}</td>
                        <td class="px-6 py-3 text-end">{{ number_format((float) $schedule->posted_sum, 2) }}</td>
                        <td class="px-6 py-3">{{ $schedule->start_date->format('Y-m-d') }} · {{ $schedule->periods }} {{ __('months') }}</td>
                        <td class="px-6 py-3">{{ __(ucfirst($schedule->status)) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
<div class="mt-4">@include('partials.pagination', ['paginator' => $schedules])</div>
@endsection
