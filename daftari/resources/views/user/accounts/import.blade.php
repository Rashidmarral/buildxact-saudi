@extends('layouts.app')

@section('title', __('Import chart of accounts'))

@section('content')
@include('user.accounting.partials.tabs')

<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Import chart of accounts') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Add many ledger accounts at once from a CSV file. A parent account must already exist or appear earlier in the file; the normal balance defaults to the account type\'s natural side.') }}</p>
</div>

@include('partials.csv-import-form', [
    'importAction' => route('app.accounts.import.store'),
    'templateUrl' => route('app.accounts.import.template'),
    'backUrl' => route('app.accounts.index'),
    'columns' => [
        ['key' => 'code', 'label' => __('Code'), 'required' => true],
        ['key' => 'name', 'label' => __('Name'), 'required' => true],
        ['key' => 'type', 'label' => __('Type (asset/liability/equity/revenue/expense)'), 'required' => true],
        ['key' => 'name_ar', 'label' => __('Name (Arabic)'), 'required' => false],
        ['key' => 'normal_balance', 'label' => __('Normal balance (debit/credit)'), 'required' => false],
        ['key' => 'category', 'label' => __('Category'), 'required' => false],
        ['key' => 'parent_code', 'label' => __('Parent account code'), 'required' => false],
    ],
])
@endsection
