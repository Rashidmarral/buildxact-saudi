@extends('layouts.app')

@section('title', $settlement->reference())

@section('content')
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <h1 class="text-xl font-bold text-slate-900">{{ $settlement->reference() }} <span class="ms-2 rounded-full {{ $settlement->status === 'void' ? 'bg-red-50 text-red-600' : 'bg-brand-50 text-brand-700' }} px-2.5 py-1 text-xs font-medium">{{ $settlement->status === 'void' ? __('Void') : __('Issued') }}</span></h1>
    <div class="flex items-center gap-3">
        @if ($settlement->status === 'issued')
            <form method="POST" action="{{ route('app.contra-settlements.void', $settlement) }}" data-confirm="{{ __('Void this offset? Both balances become open again.') }}">
                @csrf
                <button type="submit" class="rounded-lg border border-red-200 text-red-600 px-4 py-2 text-sm font-semibold hover:bg-red-50">{{ __('Void') }}</button>
            </form>
        @endif
        <a href="{{ route('app.contra-settlements.index') }}" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-semibold text-slate-600">{{ __('← Back') }}</a>
    </div>
</div>

<div class="max-w-3xl rounded-xl border border-slate-100 bg-white p-6">
    <dl class="grid gap-4 sm:grid-cols-4 text-sm">
        <div><dt class="text-xs uppercase text-slate-500">{{ __('Date') }}</dt><dd class="mt-1 font-medium">{{ $settlement->date->format('Y-m-d') }}</dd></div>
        <div><dt class="text-xs uppercase text-slate-500">{{ __('Customer') }}</dt><dd class="mt-1 font-medium">{{ $settlement->client->name }}</dd></div>
        <div><dt class="text-xs uppercase text-slate-500">{{ __('Supplier') }}</dt><dd class="mt-1 font-medium">{{ $settlement->supplier->name }}</dd></div>
        <div><dt class="text-xs uppercase text-slate-500">{{ __('Amount') }}</dt><dd class="mt-1 font-medium">{{ \App\Support\Money::format($settlement->amount) }}</dd></div>
    </dl>
    @if ($settlement->notes)<p class="mt-4 text-sm text-slate-600">{{ $settlement->notes }}</p>@endif

    <h2 class="mt-6 text-sm font-semibold text-slate-800">{{ __('Documents settled') }}</h2>
    <table class="mt-2 w-full text-sm">
        @foreach ($settlement->allocations as $a)
            <tr class="border-t border-slate-50">
                <td class="py-2">
                    @if ($a->invoicePayment)
                        {{ __('Invoice') }} <a href="{{ route('app.invoices.show', $a->invoicePayment->invoice) }}" class="text-brand-700 hover:underline">{{ $a->invoicePayment->invoice->invoice_number }}</a>
                    @elseif ($a->billPayment)
                        {{ __('Bill') }} <a href="{{ route('app.bills.show', $a->billPayment->bill) }}" class="text-brand-700 hover:underline">{{ $a->billPayment->bill->bill_number }}</a>
                    @else
                        {{ __('Settled document (removed)') }}
                    @endif
                </td>
                <td class="py-2 text-end">{{ \App\Support\Money::format($a->amount) }}</td>
            </tr>
        @endforeach
    </table>
</div>
@endsection
