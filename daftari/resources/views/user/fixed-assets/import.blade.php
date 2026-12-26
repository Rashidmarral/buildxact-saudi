@extends('layouts.app')

@section('title', __('Import fixed assets'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Import fixed assets') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Bring in an existing asset register. Each asset is loaded as an opening position as of its as_of_date: one entry debits Fixed Assets, credits Accumulated Depreciation for what was already depreciated and the rest to Owner\'s Equity. Depreciation resumes the month after as_of_date. Do not also load the same assets through Opening balances or a manual journal.') }}</p>
</div>

@include('partials.csv-import-form', [
    'importAction' => route('app.fixed-assets.import.store'),
    'templateUrl' => route('app.fixed-assets.import.template'),
    'backUrl' => route('app.fixed-assets.index'),
    'columns' => [
        ['key' => 'name', 'label' => __('Asset name'), 'required' => true],
        ['key' => 'acquisition_date', 'label' => __('Acquisition date (YYYY-MM-DD)'), 'required' => true],
        ['key' => 'acquisition_cost', 'label' => __('Acquisition cost'), 'required' => true],
        ['key' => 'useful_life_years', 'label' => __('Useful life (years)'), 'required' => true],
        ['key' => 'as_of_date', 'label' => __('As-of date (accumulated depreciation is up to this date)'), 'required' => true],
        ['key' => 'salvage_value', 'label' => __('Salvage value'), 'required' => false],
        ['key' => 'depreciation_method', 'label' => __('Method (straight_line or declining_balance)'), 'required' => false],
        ['key' => 'accumulated_depreciation', 'label' => __('Accumulated depreciation so far'), 'required' => false],
        ['key' => 'serial_number', 'label' => __('Serial number'), 'required' => false],
        ['key' => 'category', 'label' => __('Category name (must already exist)'), 'required' => false],
        ['key' => 'branch', 'label' => __('Branch name (must already exist)'), 'required' => false],
        ['key' => 'notes', 'label' => __('Notes'), 'required' => false],
    ],
])
@endsection
