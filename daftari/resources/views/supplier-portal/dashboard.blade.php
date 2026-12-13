@extends('layouts.portal')

@section('title', __('Dashboard'))

@section('content')
<h1 class="text-xl font-bold text-slate-900 mb-1">{{ __('Welcome, :name', ['name' => $supplier->name]) }}</h1>
<p class="text-sm text-slate-500 mb-6">{{ $supplier->company->name }}</p>

<div class="grid grid-cols-1 gap-4 sm:grid-cols-3 mb-8">
    <div class="bg-white rounded-xl border border-slate-100 p-5">
        <p class="text-xs font-medium text-slate-500 mb-1">{{ __('Still to be paid to you') }}</p>
        <p class="text-2xl font-bold text-slate-900">{{ \App\Support\Money::format($outstanding) }}</p>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-5">
        <p class="text-xs font-medium text-slate-500 mb-1">{{ __('Of which past due') }}</p>
        <p class="text-2xl font-bold {{ $overdue > 0 ? 'text-red-600' : 'text-slate-900' }}">{{ \App\Support\Money::format($overdue) }}</p>
    </div>
    <div class="bg-white rounded-xl border border-slate-100 p-5">
        <p class="text-xs font-medium text-slate-500 mb-1">{{ __('Open bills') }}</p>
        <p class="text-2xl font-bold text-slate-900">{{ $openCount }}</p>
    </div>
</div>

<div class="flex items-center justify-between mb-3">
    <h2 class="font-semibold text-slate-900">{{ __('Recent bills') }}</h2>
    <a href="{{ route('supplier-portal.bills') }}" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('View all') }}</a>
</div>
@include('supplier-portal.partials.bills-table', ['bills' => $recentBills])
@endsection
