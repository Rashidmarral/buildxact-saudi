@extends('layouts.app')

@section('title', __('Import journal entries'))

@section('content')
@include('user.accounting.partials.tabs')

<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Import journal entries') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('One row per journal line; rows with the same reference form one entry. Each entry must balance and use active account codes. Entries at or above your approval threshold go to Pending approvals.') }}</p>
</div>

@include('partials.csv-import-form', [
    'importAction' => route('app.journals.import.store'),
    'templateUrl' => route('app.journals.import.template'),
    'backUrl' => route('app.journals.index'),
    'columns' => [
        ['key' => 'reference', 'label' => __('Reference (groups lines into an entry)'), 'required' => true],
        ['key' => 'date', 'label' => __('Date (YYYY-MM-DD)'), 'required' => true],
        ['key' => 'description', 'label' => __('Description'), 'required' => true],
        ['key' => 'account_code', 'label' => __('Account code'), 'required' => true],
        ['key' => 'debit', 'label' => __('Debit'), 'required' => false],
        ['key' => 'credit', 'label' => __('Credit'), 'required' => false],
        ['key' => 'memo', 'label' => __('Memo'), 'required' => false],
    ],
])
@endsection
