@extends('layouts.app')

@section('title', __('End-of-Service Provision Estimate'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-xl font-bold text-slate-900">{{ __('End-of-Service Provision Estimate') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('For every active employee, as if employment ended on the date below — the standard basis for a year-end accrual, not a resignation-discounted figure.') }}</p>
    </div>
    <a href="{{ route('app.employees.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back to employees') }}</a>
</div>

<div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 mb-6">
    {{ __('This is a read-only estimate — nothing here is posted or saved. Nobody\'s employment status changes. Once you\'re ready to book the accrual, post it as a Manual Journal Entry using the total below.') }}
</div>

<form method="GET" action="{{ route('app.employees.end-of-service-estimate') }}" class="flex items-end gap-3 mb-6">
    <div>
        <label class="block text-xs font-medium text-slate-500 mb-1">{{ __('Estimate as of') }}</label>
        <input type="date" name="as_of" value="{{ $asOf->format('Y-m-d') }}" class="rounded-lg border border-slate-200 text-sm">
    </div>
    <button type="submit" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Refresh') }}</button>
</form>

<div class="bg-white rounded-xl border border-slate-100">
    @if ($rows->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No active employees.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium">{{ __('Employee') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Hire date') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Years of service') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Gratuity days') }}</th>
                    <th class="px-6 py-3 font-medium text-end">{{ __('Estimated provision (SAR)') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-6 py-3 font-medium text-slate-900">{{ $row->employee->full_name }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ $row->employee->hire_date->format('Y-m-d') }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ number_format($row->years_of_service, 2) }}</td>
                        <td class="px-6 py-3 text-end text-slate-500">{{ number_format($row->gratuity_days, 2) }}</td>
                        <td class="px-6 py-3 text-end font-medium text-slate-900">{{ number_format($row->gratuity_amount, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="border-t-2 border-slate-800 font-semibold text-slate-900">
                    <td class="px-6 py-3" colspan="4">{{ __('Total') }}</td>
                    <td class="px-6 py-3 text-end">SAR {{ number_format($total, 2) }}</td>
                </tr>
            </tfoot>
        </table>
    @endif
</div>
@endsection
