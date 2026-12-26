@extends('layouts.app')

@section('title', __('Income Tax Estimate'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-xl font-bold text-slate-900">{{ __('Income Tax Estimate') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('For a company with non-Saudi/non-GCC ownership — an internal planning estimate, not a substitute for your official return filed with ZATCA.') }}</p>
    </div>
    <a href="{{ route('app.income-tax.create') }}" class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('New estimate') }}</a>
</div>

<x-list-toolbar>
<div class="bg-white rounded-xl border border-slate-100">
    @if ($calculations->isEmpty())
        <p class="px-6 py-8 text-sm text-slate-500">{{ __('No income tax estimates yet.') }}</p>
    @else
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-slate-500 border-b border-slate-100">
                    <th class="px-6 py-3 font-medium">{{ __('Period ending') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Taxable profit') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Tax due') }}</th>
                    <th class="px-6 py-3 font-medium">{{ __('Created') }}</th>
                    <th class="px-6 py-3 font-medium"></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($calculations as $calculation)
                    <tr class="border-b border-slate-50 last:border-0">
                        <td class="px-6 py-3">{{ $calculation->period_end_date->format('Y-m-d') }}</td>
                        <td class="px-6 py-3">SAR {{ number_format($calculation->taxable_profit, 2) }}</td>
                        <td class="px-6 py-3 font-semibold text-slate-900">SAR {{ number_format($calculation->tax_due, 2) }}</td>
                        <td class="px-6 py-3 text-slate-500">{{ $calculation->created_at->format('Y-m-d') }}</td>
                        <td class="px-6 py-3 text-right">
                            <div class="flex items-center justify-end gap-1.5">
                                <x-icon-button href="{{ route('app.income-tax.show', $calculation) }}" icon="eye" title="{{ __('View') }}" />
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
</x-list-toolbar>

<div class="mt-4">@include('partials.pagination', ['paginator' => $calculations])</div>
@endsection
