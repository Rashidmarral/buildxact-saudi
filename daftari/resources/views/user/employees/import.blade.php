@extends('layouts.app')

@section('title', __('Import employees'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Import employees') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Add many employees at once from a CSV file. Employee numbers are assigned automatically.') }}</p>
</div>

@include('partials.csv-import-form', [
    'importAction' => route('app.employees.import.store'),
    'templateUrl' => route('app.employees.import.template'),
    'backUrl' => route('app.employees.index'),
    'columns' => [
        ['key' => 'full_name', 'label' => __('Full name'), 'required' => true],
        ['key' => 'hire_date', 'label' => __('Hire date (YYYY-MM-DD)'), 'required' => true],
        ['key' => 'basic_salary', 'label' => __('Basic salary'), 'required' => true],
        ['key' => 'nationality', 'label' => __('Nationality'), 'required' => false],
        ['key' => 'is_saudi', 'label' => __('Saudi? (yes/no — defaults from nationality)'), 'required' => false],
        ['key' => 'national_id', 'label' => __('National ID / Iqama'), 'required' => false],
        ['key' => 'mobile', 'label' => __('Mobile'), 'required' => false],
        ['key' => 'email', 'label' => __('Email'), 'required' => false],
        ['key' => 'job_title', 'label' => __('Job title'), 'required' => false],
        ['key' => 'department', 'label' => __('Department'), 'required' => false],
        ['key' => 'housing_allowance', 'label' => __('Housing allowance'), 'required' => false],
        ['key' => 'transport_allowance', 'label' => __('Transport allowance'), 'required' => false],
        ['key' => 'other_allowance', 'label' => __('Other allowance'), 'required' => false],
        ['key' => 'iban', 'label' => __('IBAN'), 'required' => false],
        ['key' => 'bank_name', 'label' => __('Bank name'), 'required' => false],
        ['key' => 'gosi_subscription_number', 'label' => __('GOSI subscription number'), 'required' => false],
    ],
])
@endsection
