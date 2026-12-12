@extends('layouts.app')

@section('title', __('Upload a Document'))

@section('content')
<div class="flex flex-wrap items-center justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-slate-900">{{ __('Upload a document') }}</h1>
        <p class="text-sm text-slate-500 mt-1">{{ __('An invoice, receipt, or bank statement — image or PDF.') }}</p>
    </div>
    <a href="{{ route('app.ai-documents.index') }}" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-600 hover:border-slate-300">{{ __('Back') }}</a>
</div>

@if ($errors->any())
    <div class="mb-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
        <ul class="list-disc ps-4">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ route('app.ai-documents.store') }}" enctype="multipart/form-data" class="bg-white rounded-xl border border-slate-100 p-6 space-y-4">
    @csrf
    <div>
        <label class="block text-sm font-medium text-slate-700">{{ __('File') }}</label>
        <input type="file" name="file" required accept="image/*,.pdf" class="mt-1 w-full rounded-lg border border-slate-200 text-sm focus:border-brand-500 focus:ring-brand-500">
        <p class="mt-1 text-xs text-slate-400">{{ __('JPG, PNG, GIF, WEBP, or PDF — up to 10 MB.') }}</p>
    </div>
    <button type="submit" class="rounded-lg bg-brand-700 px-5 py-2 text-sm font-semibold text-white hover:bg-brand-800">{{ __('Upload') }}</button>
</form>
@endsection
