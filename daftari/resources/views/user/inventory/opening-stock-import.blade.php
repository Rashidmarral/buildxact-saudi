@extends('layouts.app')

@section('title', __('Import opening stock'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Import opening stock') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Load starting quantities per item and warehouse. Each line is recorded as a stock increase valued at the item\'s purchase price, so it also posts to Inventory and the Inventory Adjustment account — set the purchase price first.') }}</p>
</div>

@include('partials.csv-import-form', [
    'importAction' => route('app.opening-stock.import.store'),
    'templateUrl' => route('app.opening-stock.import.template'),
    'backUrl' => route('app.stock-adjustments.index'),
    'columns' => [
        ['key' => 'sku', 'label' => __('Item SKU or barcode'), 'required' => true],
        ['key' => 'warehouse', 'label' => __('Warehouse name (optional if you have only one)'), 'required' => false],
        ['key' => 'quantity', 'label' => __('Quantity'), 'required' => true],
    ],
])
@endsection
