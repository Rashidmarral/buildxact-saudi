@extends('layouts.app')

@section('title', __('Import documents'))

@section('content')
<div class="mb-6">
    <h1 class="text-2xl font-bold text-slate-900">{{ __('Import invoices, bills and payments') }}</h1>
    <p class="text-sm text-slate-500 mt-1">{{ __('Bring open documents over from another system. You see a full preview first, and nothing is saved until you confirm.') }}</p>
</div>

@if (session('import_failures'))
    <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
        <p class="font-semibold mb-1">{{ __('Not imported:') }}</p>
        <ul class="list-disc ps-5">@foreach (session('import_failures') as $f)<li>{{ $f }}</li>@endforeach</ul>
    </div>
@endif

<div class="mb-4 flex gap-2">
    @foreach (['invoices' => __('Invoices'), 'bills' => __('Bills'), 'payments' => __('Customer payments')] as $key => $label)
        @continue($key === 'bills' ? ! auth()->user()->hasPermission('purchases') : ! auth()->user()->hasPermission('invoices'))
        <a href="{{ route('app.document-import.show', ['type' => $key]) }}" class="rounded-lg px-4 py-2 text-sm font-semibold {{ $type === $key ? 'bg-brand-600 text-white' : 'border border-slate-200 bg-white text-slate-600 hover:border-slate-300' }}">{{ $label }}</a>
    @endforeach
</div>

<div class="rounded-xl border border-slate-100 bg-white p-6">
    @if ($type === 'invoices')
        <p class="mb-3 text-sm text-slate-600">{{ __('One row per invoice line; rows with the same invoice number form one invoice. Imported invoices post to receivables and revenue like any issued invoice, but are never sent to ZATCA — they were already issued in your old system.') }}</p>
    @elseif ($type === 'bills')
        <p class="mb-3 text-sm text-slate-600">{{ __('One row per bill line; rows with the same bill number form one bill. Imported bills post to payables and expenses; stock is not changed.') }}</p>
    @else
        <p class="mb-3 text-sm text-slate-600">{{ __('One row per payment received. Import the invoices first; each payment must match an open invoice and cannot exceed what is still due.') }}</p>
    @endif

    <table class="mb-5 w-full text-sm">
        <thead><tr class="text-slate-500 border-b border-slate-100"><th class="py-2 text-start font-medium">{{ __('Column') }}</th><th class="py-2 text-start font-medium">{{ __('Meaning') }}</th><th class="py-2 text-start font-medium">{{ __('Required') }}</th></tr></thead>
        <tbody>
        @foreach ($columns as [$key, $label, $required])
            <tr class="border-b border-slate-50"><td class="py-2 font-mono text-xs">{{ $key }}</td><td class="py-2">{{ $label }}</td><td class="py-2">{{ $required ? __('Yes') : __('No') }}</td></tr>
        @endforeach
        </tbody>
    </table>

    @error('file')<p class="mb-3 text-sm text-red-600">{{ $message }}</p>@enderror
    <form method="POST" action="{{ route('app.document-import.preview') }}" enctype="multipart/form-data" class="flex flex-wrap items-center gap-3">
        @csrf
        <input type="hidden" name="type" value="{{ $type }}">
        <input type="file" name="file" accept=".csv,.txt" required class="text-sm">
        <button class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-semibold text-white hover:bg-brand-700">{{ __('Preview') }}</button>
        <a href="{{ route('app.document-import.template', $type) }}" class="text-sm font-semibold text-brand-700 hover:underline">{{ __('Download template') }}</a>
    </form>
</div>
@endsection
