@extends('layouts.portal')

@section('title', __('Bills'))

@section('content')
<h1 class="text-xl font-bold text-slate-900 mb-6">{{ __('Bills') }}</h1>
@include('supplier-portal.partials.bills-table', ['bills' => $bills])
<div class="mt-4">{{ $bills->links() }}</div>
@endsection
